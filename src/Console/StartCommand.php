<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Console;

use CodeMode\BooleanSetting;
use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Laravel\Config;
use CodeMode\Laravel\Drivers\Driver;
use CodeMode\Laravel\Drivers\DriverRegistry;
use CodeMode\Laravel\InvalidConfig;
use CodeMode\Laravel\RunnerManager;
use CodeMode\Laravel\Settings;
use CodeMode\Laravel\Setup\Bwrap;
use CodeMode\Laravel\Setup\Foreground;
use CodeMode\Laravel\Setup\Scripts;
use CodeMode\NoCoreDump;
use Dotenv\Dotenv;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * codemode:start: runs the long-lived process of a runner in the foreground,
 * for a process supervisor. Today only workerd has one: its sidecar.
 *
 * The values come from the config, not from env(), so the command works
 * after config:cache. The token goes to the sidecar in its environment only,
 * never in argv. The sidecar replaces this PHP process (Foreground), so a
 * SIGKILL of the command leaves no sidecar and no workerd.
 *
 * bwrap: the `bwrap` key of the block (CODEMODE_WORKERD_BWRAP) is the
 * setting. true: bwrap must run, else the command fails. false: no bwrap.
 * Not set: try bwrap; at a terminal, go on without it when it cannot run;
 * with no terminal, fail. --bwrap and --no-bwrap override the setting.
 */
class StartCommand extends Command
{
    protected $signature = 'codemode:start
        {--runner= : The runner block to start. Default: codemode.default}
        {--bwrap : workerd: run workerd in bwrap (Linux namespaces) for this start, whatever the setting. Needs a unix socket URL}
        {--no-bwrap : workerd: run workerd without bwrap for this start, whatever the setting}
        {--heap-mb= : workerd: the V8 heap cap of each isolate, in MB (sidecar default: 128)}
        {--max-rss-mb= : workerd: restart workerd past this resident memory, in MB (sidecar default: 2048)}';

    protected $description = 'Run the long-lived process of the code mode runner (the workerd sidecar) in the foreground';

    /** The default unix socket under the storage directory. */
    public const SOCKET = 'codemode/workerd.sock';

    /**
     * The environment names that the long-lived process always gets from
     * this process, also when the env file of the app sets them.
     */
    public const ENV_NAMES = ['PATH', 'HOME', 'USER', 'LOGNAME', 'LANG', 'LANGUAGE', 'TZ', 'TMPDIR', 'XDG_CACHE_HOME', 'XDG_RUNTIME_DIR', 'WORKERD_BIN', 'LD_LIBRARY_PATH', 'PHPRC', 'PHP_INI_SCAN_DIR'];

    /** @var resource|null the lock of the URL; the long-lived process keeps it open */
    protected $lock = null;

    /**
     * The default socket path: under the real path of the storage directory,
     * so that a storage link of a release does not get into the env file.
     */
    public static function socketPath(string $storage): string
    {
        $real = realpath($storage);

        return ($real !== false ? $real : rtrim($storage, '/')).'/'.self::SOCKET;
    }

    public function handle(RunnerManager $manager, Scripts $scripts, Foreground $foreground): int
    {
        try {
            $settings = $manager->settings();
        } catch (RunnerUnavailable $e) {
            $this->components->error('The codemode config is not valid: '.$e->getMessage());

            return self::FAILURE;
        }

        $name = $this->option('runner');
        $name = is_string($name) && $name !== '' ? $name : $settings->default;

        try {
            $block = $settings->block($name);
            $driver = $manager->driver($name, $settings);
        } catch (InvalidConfig|RunnerUnavailable $e) {
            $this->components->error("The {$name} runner is not valid: ".$e->getMessage());

            return self::FAILURE;
        }

        $driverName = (string) $block['driver'];
        $registry = $manager->drivers();

        if ($driver === null && ! array_key_exists($name, $settings->runners)) {
            $this->components->error("There is no runner \"{$name}\". Runner blocks: ".implode(', ', array_keys($settings->runners)).'.');

            return self::FAILURE;
        }

        if ($driver === null) {
            $this->components->error("The {$name} runner has the driver {$driverName}, and no installed package declares it.");

            return self::FAILURE;
        }

        $hook = $driver->source === Driver::MANIFEST ? $registry->hook($driverName, DriverRegistry::START_KEY) : null;

        if ($driverName !== 'workerd' && ($this->option('bwrap') || $this->option('no-bwrap'))) {
            $this->components->warn("--bwrap and --no-bwrap are for workerd only. They do nothing for the {$name} runner.");
        }

        if ($driverName !== 'workerd' && $hook === null) {
            $this->components->info("The {$name} runner has no long-lived process. Nothing to start.");

            return self::SUCCESS;
        }

        if (! $driver->installed) {
            $this->components->error("The {$name} runner needs the package ".($driver->package ?? 'that declares the driver').'.');

            if ($driver->source === Driver::FIXED) {
                $this->line("  Run: composer require {$driver->package} && php artisan codemode:install {$driverName}");
            }

            return self::FAILURE;
        }

        try {
            return $hook !== null
                ? $this->startHook($scripts, $foreground, $name, $block, $hook)
                : $this->startWorkerd($scripts, $foreground, $settings, $name, $block, (string) $driver->setupScript);
        } catch (RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * @param  array<string, mixed>  $block
     */
    protected function startWorkerd(Scripts $scripts, Foreground $foreground, Settings $settings, string $name, array $block, string $script): int
    {
        $urlEnv = $this->envName($name, 'url');
        $tokenEnv = $this->envName($name, 'token');
        $url = $block['url'] ?? Config::DEFAULTS['runners']['workerd']['url'];
        $token = $block['token'] ?? null;

        if (! is_string($url) || $url === '') {
            $this->components->error("The {$name} runner has no URL. Set {$urlEnv}.");

            return self::FAILURE;
        }

        if (! self::servable($url)) {
            // Not in the component line: it would cut the base path out of a socket path.
            $this->components->error('The URL of the sidecar is not valid.');
            $this->line("  The URL of the sidecar must be http://<host>:<port> or unix://<absolute path>. It is {$url}. Set {$urlEnv}.");

            return self::FAILURE;
        }

        if ($token !== null && (! is_string($token) || $token === '')) {
            $token = null;
        }

        $socket = str_starts_with($url, 'unix://') ? substr($url, strlen('unix://')) : null;
        $bwrapEnv = $this->envName($name, 'bwrap');
        $raw = $block['bwrap'] ?? null;
        // null: not set. Else a boolean setting (rule 14.6): true, false, 1, 0, "1", "0", "true" or "false".
        $setting = $raw === null ? null : BooleanSetting::tryFrom($raw);

        if ($raw !== null && $setting === null) {
            $this->components->error("{$bwrapEnv} must be true or false. It is ".var_export($raw, true).'.');

            return self::FAILURE;
        }

        if ($this->option('bwrap') && $this->option('no-bwrap')) {
            $this->components->error('Give --bwrap or --no-bwrap, not both.');

            return self::INVALID;
        }

        // true: bwrap must run. false: no bwrap. null: try it.
        $want = $this->option('bwrap') ? true : ($this->option('no-bwrap') ? false : $setting);
        $source = match (true) {
            (bool) $this->option('bwrap') => '--bwrap',
            (bool) $this->option('no-bwrap') => '--no-bwrap',
            default => $bwrapEnv.'='.($setting ? 'true' : 'false'),
        };

        if ($want === true && $socket === null) {
            // Not in the component line: it would cut the base path out of the socket path.
            $this->components->error("bwrap is on ({$source}), and bwrap needs a unix socket: in bwrap, workerd has no network.");
            $this->line("  Set this line in .env: {$urlEnv}=unix://".self::socketPath($this->laravel->storagePath()));
            $this->line('  Or run: php artisan codemode:install workerd --socket');

            return self::FAILURE;
        }

        if ($token === null && $socket === null) {
            $this->components->error("The {$name} runner has no token. Run php artisan codemode:install workerd, or set {$tokenEnv}.");

            return self::FAILURE;
        }

        $bwrap = $this->bwrap($scripts, $script, $want, $source, $bwrapEnv, $urlEnv, $url, $socket !== null, $name, array_key_exists('bwrap', $block));

        if ($bwrap === null) {
            return self::FAILURE;
        }

        // A second codemode:start can make the directory at the same moment: check it again.
        if ($socket !== null && ! is_dir(dirname($socket)) && ! @mkdir(dirname($socket), 0700, true) && ! is_dir(dirname($socket))) {
            $this->components->error('Cannot create the directory '.dirname($socket).' of the socket.');

            return self::FAILURE;
        }

        if ($this->served($url, $socket)) {
            $this->components->error('The URL of the sidecar is already served.');
            $this->line("  Something already listens on {$url}. Stop it, or set {$urlEnv} to another address.");

            return self::FAILURE;
        }

        if (! $this->lock($url, $socket)) {
            $this->components->error('The URL of the sidecar is already served.');
            $this->line("  Another codemode:start runs for {$url}. Stop it, or set {$urlEnv} to another address.");

            return self::FAILURE;
        }

        $command = $scripts->command($script, [
            "--url={$url}",
            // The sidecar's time cap is never below the time limit of the app.
            '--timeout-ms='.$settings->limits->timeoutMs,
            ...$this->passThrough(),
            ...($bwrap ? ['--bwrap'] : []),
            ...($token === null ? ['--no-token'] : []),
        ]);

        $env = $this->environment();

        if ($token !== null) {
            $env['CODEMODE_WORKERD_TOKEN'] = $token;
        }

        $this->line("  Starting the workerd sidecar at {$url}.");

        if ($token === null) {
            $this->line('  No token: each process that can open the socket can run programs.');
        }

        return $this->foreground($foreground, $command, $env);
    }

    /**
     * Runs workerd in bwrap or not, by the rules of the class comment. Prints
     * one line. Null when the command must fail; it printed why.
     */
    protected function bwrap(Scripts $scripts, string $script, ?bool $want, string $source, string $bwrapEnv, string $urlEnv, string $url, bool $socket, string $name, bool $hasKey): ?bool
    {
        if ($want === false) {
            $this->line("  bwrap is off ({$source}): workerd runs with no outer sandbox.");

            return false;
        }

        // $hasKey false: an app that published config/codemode.php before
        // the bwrap setting. Then the setting cannot be read.
        $unset = $hasKey
            ? "{$bwrapEnv} is not set"
            : "The {$name} block of config/codemode.php has no 'bwrap' key, so codemode:start cannot read {$bwrapEnv}";

        if ($want === null && ! $hasKey) {
            $this->components->warn("{$unset}.");
            $this->line("  Add 'bwrap' => env('{$bwrapEnv}'), to the {$name} block of config/codemode.php.");
        }

        $reason = $socket
            ? (Bwrap::socketReason($urlEnv, substr($url, strlen('unix://'))) ?? Bwrap::check($scripts, $script, $this->laravel->basePath()))
            : Bwrap::tcpReason($urlEnv, $url);

        if ($reason === null) {
            $this->line('  bwrap is on ('.($want === true ? $source : ($hasKey ? $unset : 'the setting is not read').', and bwrap can run here').').');

            return true;
        }

        if ($want === true) {
            $this->components->error("bwrap is on ({$source}), but {$reason}.");
            $this->line("  codemode:start does not start workerd without bwrap. Start with --no-bwrap, or set {$bwrapEnv}=false.");

            return null;
        }

        $socketFix = Bwrap::socketFixes($urlEnv, $reason) ? ' To turn bwrap on, run php artisan codemode:install workerd --socket.' : '';

        if ($this->input->isInteractive() && $this->hasTerminal()) {
            $this->components->warn("bwrap is off: {$reason}. workerd runs with no outer sandbox.".$socketFix);

            return false;
        }

        $this->components->error("bwrap cannot be on: {$reason}.");
        $this->line(! $hasKey
            ? "  There is no terminal (or --no-interaction is set). Start with --no-bwrap to run workerd without bwrap.{$socketFix}"
            : "  {$unset}, and there is no terminal (or --no-interaction is set). Start with --no-bwrap, or set {$bwrapEnv}=false, to run workerd without bwrap.{$socketFix}");

        return null;
    }

    /** Is stdin a terminal? Only stdin decides, also when APP_ENV is testing. */
    protected function hasTerminal(): bool
    {
        return defined('STDIN') && stream_isatty(STDIN);
    }

    /**
     * The start script of a third-party runner package. It gets the block
     * name in CODEMODE_RUNNER_NAME and the block as JSON in
     * CODEMODE_RUNNER_CONFIG.
     *
     * @param  array<string, mixed>  $block
     */
    protected function startHook(Scripts $scripts, Foreground $foreground, string $name, array $block, string $script): int
    {
        $env = $this->environment();
        $env['CODEMODE_RUNNER_NAME'] = $name;
        $env['CODEMODE_RUNNER_CONFIG'] = (string) json_encode($block, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $this->components->info("Starting vendor/bin/{$script} for the {$name} runner.");

        return $this->foreground($foreground, $scripts->command($script), $env);
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $env
     */
    protected function foreground(Foreground $foreground, array $command, array $env): int
    {
        // The long-lived process starts with a core limit of 1 byte: a core holds programs and tool results.
        NoCoreDump::apply();

        return $foreground->run($command, $env);
    }

    /** @return list<string> */
    protected function passThrough(): array
    {
        $args = [];

        foreach (['heap-mb', 'max-rss-mb'] as $option) {
            $value = $this->option($option);

            if (is_string($value) && $value !== '') {
                $args[] = "--{$option}={$value}";
            }
        }

        return $args;
    }

    /**
     * The environment of this process for the child, without the names that
     * the env file of the app sets (Laravel puts its values in the process
     * environment: APP_KEY, DB_PASSWORD and so on) and without the CODEMODE_
     * names: the child gets the values of the config, not of env(). The names
     * of ENV_NAMES always stay. Other names of the host stay too: a PHP build
     * can need its own (a wrapper script of a PHP install sets some).
     *
     * @return array<string, string>
     */
    protected function environment(): array
    {
        $appNames = $this->appEnvNames();
        $env = [];

        foreach (getenv() as $key => $value) {
            if (! is_string($key) || ! is_string($value) || str_starts_with($key, 'CODEMODE_')) {
                continue;
            }

            if (in_array($key, self::ENV_NAMES, true) || ($appNames !== null && ! isset($appNames[$key]))) {
                $env[$key] = $value;
            }
        }

        return $env;
    }

    /**
     * The names that the env file of the app sets. An empty list when there
     * is no env file. Null when the file cannot be read: then the child gets
     * only ENV_NAMES.
     *
     * @return array<string, true>|null
     */
    protected function appEnvNames(): ?array
    {
        $path = $this->laravel->environmentFilePath();

        if (! is_file($path)) {
            return [];
        }

        try {
            $names = array_keys(Dotenv::parse((string) file_get_contents($path)));
        } catch (Throwable) {
            return null;
        }

        return array_fill_keys(array_map('strval', $names), true);
    }

    /** http://<host>[:<port>][/], or unix://<absolute path>. */
    protected static function servable(string $url): bool
    {
        if (str_starts_with($url, 'unix://')) {
            return str_starts_with(substr($url, strlen('unix://')), '/') && strlen($url) > strlen('unix:///');
        }

        $parts = parse_url($url);

        return is_array($parts)
            && ($parts['scheme'] ?? null) === 'http'
            && ($parts['host'] ?? '') !== ''
            && ! isset($parts['user'])
            && ! isset($parts['pass'])
            && ! isset($parts['query'])
            && ! isset($parts['fragment'])
            && in_array($parts['path'] ?? '', ['', '/'], true);
    }

    /**
     * Takes the lock of the URL: a file next to the socket, or under
     * storage/codemode for TCP. Two runs of codemode:start at the same moment
     * cannot both pass the check of served(). The fd stays open through the
     * exec, so the long-lived process holds the lock until it ends.
     */
    protected function lock(string $url, ?string $socket): bool
    {
        if ($socket !== null) {
            $path = "{$socket}.lock";
        } else {
            $dir = $this->laravel->storagePath('codemode');

            if (! is_dir($dir)) {
                @mkdir($dir, 0700, true);
            }
            $path = "{$dir}/workerd-".substr(hash('sha256', $url), 0, 16).'.lock';
        }

        $lock = @fopen($path, 'c');

        if ($lock === false) {
            throw new RuntimeException("Cannot open the lock file {$path}.");
        }

        if (! flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);

            return false;
        }

        $this->lock = $lock;

        return true;
    }

    /** Does a process already accept connections on the URL? */
    protected function served(string $url, ?string $socket): bool
    {
        if ($socket !== null) {
            $address = "unix://{$socket}";
        } else {
            $parts = parse_url($url);

            if (! is_array($parts) || ! isset($parts['host'])) {
                return false;
            }
            $address = 'tcp://'.$parts['host'].':'.($parts['port'] ?? (($parts['scheme'] ?? 'http') === 'https' ? 443 : 80));
        }

        $connection = @stream_socket_client($address, $code, $message, 0.5);

        if ($connection === false) {
            return false;
        }

        fclose($connection);

        return true;
    }

    protected function envName(string $name, string $key): string
    {
        return Config::envFor("runners.{$name}.{$key}") ?? "codemode.runners.{$name}.{$key}";
    }
}
