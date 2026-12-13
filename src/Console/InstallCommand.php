<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Console;

use CodeMode\BooleanSetting;
use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Laravel\Config;
use CodeMode\Laravel\Drivers\Driver;
use CodeMode\Laravel\Drivers\DriverRegistry;
use CodeMode\Laravel\Inputs;
use CodeMode\Laravel\InvalidConfig;
use CodeMode\Laravel\RunnerManager;
use CodeMode\Laravel\Setup\Bwrap;
use CodeMode\Laravel\Setup\CloudflareSetup;
use CodeMode\Laravel\Setup\EnvFile;
use CodeMode\Laravel\Setup\Scripts;
use CodeMode\RunnerFault;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

/**
 * codemode:install {runner}: checks the runner package, runs the setup
 * script of the package as a child process, and writes the env lines of the
 * runner. It never prints a token. It deploys the Cloudflare Worker only at
 * a terminal, after a yes (see cloudflare()). Without a terminal and with no
 * Worker in the env file, the cloudflare install exits 1 with the steps.
 *
 * workerd: bwrap is on when it can run. It cannot: at a terminal the install
 * writes bwrap off and goes on; with no terminal or with --no-interaction it
 * fails, unless --no-bwrap is given. A URL or a bwrap setting from outside
 * the env file (a process env var) wins over a line of the env file, so the
 * install obeys it.
 */
class InstallCommand extends Command
{
    protected $signature = 'codemode:install
        {runner? : interpreter, process, workerd, sandbox, cloudflare, or the driver of another runner package}
        {args?* : Arguments for the setup script of the runner package. Put them after --}
        {--force : workerd: make a new token, also when the env file has one}
        {--socket : workerd: listen on a unix socket in storage/codemode, also when the env file has a TCP URL. bwrap needs it}
        {--no-bwrap : workerd: do not check bwrap, and write bwrap off. Without it and with no terminal, the install fails when bwrap cannot be on}
        {--composer=global : The Composer binary, when the command installs the runner package}';

    protected $description = 'Install a code mode runner: the package check, the setup script and the env lines';

    /** The env names that this command writes. */
    public const RUNNER_ENV = 'CODEMODE_RUNNER';

    public const WORKERD_TOKEN_ENV = 'CODEMODE_WORKERD_TOKEN';

    public const WORKERD_URL_ENV = 'CODEMODE_WORKERD_URL';

    public const WORKERD_BWRAP_ENV = Bwrap::ENV;

    /** The engine path of the process runner, that --to=<path> writes. */
    public const PROCESS_BINARY_ENV = 'CODEMODE_PROCESS_BINARY';

    /** The oldest wrangler that the Cloudflare deploy takes. */
    public const MIN_WRANGLER = '4.156.0';

    /** A Worker name that the deploy script takes. */
    public const WORKER_NAME = '/^codemode-[a-z0-9]([a-z0-9-]*[a-z0-9])?$/';

    /** GET /health tries after a deploy, 2 s apart: a new workers.dev URL can take some seconds. */
    public const CHECK_TRIES_AFTER_DEPLOY = 15;

    /** The seconds between two checks of a Worker after a deploy. */
    public const CHECK_PAUSE_SECONDS = 2;

    /** The first step for a Worker that has no token or refuses it, when this run did not deploy. */
    public const NEW_TOKEN_HINT = 'If the Worker was deployed in the last minute, run this command again first: a new token takes some seconds to work.';

    /** The bytes of a new workerd token: 64 hex characters. */
    public const TOKEN_BYTES = 32;

    /** The longest path of a unix socket (sun_path of Linux, without the NUL byte). */
    public const MAX_SOCKET_PATH = 107;

    /** True when this run changed a line of the env file. */
    protected bool $envChanged = false;

    /** True when the env file has other cloudflare lines than the cached config. */
    protected bool $configStale = false;

    /** The socket path under storage, when bwrap is off because it is too long. */
    protected ?string $longSocket = null;

    public function handle(RunnerManager $manager, Scripts $scripts): int
    {
        $registry = $manager->drivers();
        $names = array_keys($registry->all());
        $name = $this->argument('runner');

        if (! is_string($name) || $name === '') {
            if (! $this->input->isInteractive()) {
                $this->components->error('Name a runner: '.implode(', ', $names).'.');
                $this->line('  Usage: php artisan codemode:install <runner>');

                return self::INVALID;
            }

            $name = (string) select('Which runner do you want to install?', $names, default: 'workerd');
        }

        if (! in_array($name, $names, true)) {
            $this->components->error("There is no runner \"{$name}\". Runners: ".implode(', ', $names).'.');

            return self::INVALID;
        }

        $driver = $registry->find($name);

        if ($driver === null) {
            return self::FAILURE;
        }

        if (! $driver->installed) {
            return $this->notInstalled($driver, $name);
        }

        if ($name !== 'workerd' && ($this->option('socket') || $this->option('force') || $this->option('no-bwrap'))) {
            $this->components->warn("--socket, --force and --no-bwrap are for workerd only. They do nothing for the {$name} runner.");
        }

        try {
            return match ($name) {
                'interpreter' => $this->interpreter(),
                'process' => $this->process($manager, $scripts, $driver),
                'workerd' => $this->workerd($scripts, $driver),
                'sandbox' => $this->sandbox($manager, $scripts, $driver),
                'cloudflare' => $this->cloudflare($manager, $scripts, $driver),
                default => $this->thirdParty($registry, $scripts, $driver),
            };
        } catch (RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }
    }

    protected function interpreter(): int
    {
        $this->components->info('The interpreter runner needs no install step.');
        $this->writeEnv([self::RUNNER_ENV => 'interpreter']);
        $this->next('php artisan codemode:runners');

        return self::SUCCESS;
    }

    /**
     * process. It always runs the engine script: the script hashes the
     * engine in place and downloads nothing when it is the engine of this
     * version, so an upgrade replaces an older engine. With --to=<path> it
     * writes CODEMODE_PROCESS_BINARY=<absolute path>, because the runner
     * looks only there or in vendor. Then it runs `return 1` on the engine,
     * and writes CODEMODE_RUNNER only when that works.
     *
     * With CODEMODE_PROCESS_BINARY set and no --to, it runs no script and
     * does not change that file (it can be a build of the user): it only
     * checks it.
     */
    protected function process(RunnerManager $manager, Scripts $scripts, Driver $driver): int
    {
        $given = $this->scriptArgs();
        $args = $given;
        $env = $this->envFile();
        $configured = $this->block($manager, 'process')['binary'] ?? null;
        $target = null;

        foreach ($args as $i => $arg) {
            if (str_starts_with($arg, '--to=') && $arg !== '--to=') {
                // The script runs in the app root: a relative path is taken from there.
                $path = substr($arg, strlen('--to='));
                $target = str_starts_with($path, '/') ? $path : rtrim($this->laravel->basePath(), '/').'/'.$path;
                $args[$i] = '--to='.$target;
            }
        }

        if ($target === null && self::filled($configured)) {
            // No arguments: only check the engine there, it can be an own build.
            if ($given === [] || ! str_starts_with((string) $configured, '/')) {
                return $this->configuredEngine($manager, (string) $configured);
            }

            // Arguments (--from, --url): the user wants a new engine. Put it where the runner looks.
            $target = (string) $configured;
            $args[] = '--to='.$target;
            $this->line("  The script installs the engine to {$target} (".self::PROCESS_BINARY_ENV.'), where the runner looks. Give -- --to=<path> for another path.');
        }

        $output = '';

        if (! $this->runScript($scripts, (string) $driver->setupScript, $args, $output)) {
            // The script names --from=<file> when a local file can help (no release asset, no network).
            if ($given === [] && str_contains($output, '--from=')) {
                $this->line('  Give the script its arguments after --, for example: php artisan codemode:install process -- --from=<path>');
            }

            return self::FAILURE;
        }

        $cause = $this->processCause($manager, $target);

        if ($cause !== null) {
            $this->components->error('The engine is installed, but "'.RunnersCommand::PROGRAM.'" does not run on the process runner.');
            $this->line("  cause: {$cause}");
            $this->line('  '.self::RUNNER_ENV.' is not written.');

            return self::FAILURE;
        }

        $values = [self::RUNNER_ENV => 'process'];

        if ($target !== null) {
            $values[self::PROCESS_BINARY_ENV] = $target;
        }

        $this->writeEnv($values, $env);

        if ($target !== null) {
            $this->line("  The runner uses the engine at {$target} (".self::PROCESS_BINARY_ENV.'), not the engine in vendor.');
            $this->outsideWins($env, self::PROCESS_BINARY_ENV, $target);
        }

        $this->deployLine($target);
        $this->next('php artisan codemode:runners');

        return self::SUCCESS;
    }

    /**
     * CODEMODE_PROCESS_BINARY (or the key binary) names an engine and no --to
     * is given: check it with `return 1`. No script runs, and the file does
     * not change.
     */
    protected function configuredEngine(RunnerManager $manager, string $binary): int
    {
        if (! str_starts_with($binary, '/')) {
            $this->components->error('The process block names the engine "'.$binary.'" ('.self::PROCESS_BINARY_ENV.'). It must be an absolute path: a relative path names another file in each working directory (artisan runs in the app root, a web request in public/).');
            $this->line('  Set '.self::PROCESS_BINARY_ENV.' to the absolute path, or remove the line to use the engine in vendor.');

            return self::FAILURE;
        }

        $this->line("  The process block names the engine {$binary} (".self::PROCESS_BINARY_ENV.'). The install does not run the engine script and does not change that file.');
        $this->line("  To install the engine of this version there, run: php artisan codemode:install process -- --to={$binary}");

        $cause = $this->processCause($manager, null);

        if ($cause !== null) {
            $this->components->error('"'.RunnersCommand::PROGRAM.'" does not run on the process runner.');
            $this->line("  cause: {$cause}");
            $this->line('  '.self::RUNNER_ENV.' is not written.');

            return self::FAILURE;
        }

        $this->writeEnv([self::RUNNER_ENV => 'process']);
        $this->next('php artisan codemode:runners');

        return self::SUCCESS;
    }

    /**
     * Runs `return 1` on the process runner, with the engine at $binary (null:
     * the binary of the config). Null when it works, else the cause.
     */
    protected function processCause(RunnerManager $manager, ?string $binary): ?string
    {
        $config = $this->laravel->make('config');
        $before = $config->get('codemode.runners');

        if ($binary !== null) {
            // The whole runners map: a config with no process block gets one with its driver.
            $runners = is_array($before) ? $before : [];
            $block = is_array($runners['process'] ?? null) ? $runners['process'] : ['driver' => 'process'];
            $config->set('codemode.runners', [...$runners, 'process' => [...$block, 'binary' => $binary]]);
        }

        try {
            return $this->runCause($manager, 'process');
        } finally {
            if ($binary !== null) {
                $config->set('codemode.runners', $before);
            }
        }
    }

    /** The deploy step: the engine of vendor goes with each new vendor/. */
    protected function deployLine(?string $target): void
    {
        $this->newLine();

        if ($target === null || str_contains($target, '/vendor/')) {
            $this->line('  Deploys: the engine is in vendor/. A composer install, a package upgrade or a deploy with a new vendor/ removes it or keeps the engine of the old version. In each deploy, run php artisan codemode:install process --no-interaction after composer install. It downloads nothing when the engine of this version is in place.');

            return;
        }

        $this->line("  Deploys: the engine at {$target} stays when vendor/ changes. After an upgrade of codemode/runner-process, run php artisan codemode:install process --no-interaction -- --to={$target} to install the engine of the new version.");
    }

    /** A value of $name from outside the env file wins over the line that this command wrote: say so. */
    protected function outsideWins(EnvFile $env, string $name, string $value): void
    {
        $outside = $this->outside($env, $name);

        if ($outside !== null && $outside !== $value) {
            $this->components->warn("{$name} is set outside the env file. Its value there ({$outside}) wins over the line {$name}={$value} of the env file. Change it where it is set.");
        }
    }

    /**
     * sandbox. When `return 1` runs already and no arguments are given, it
     * only writes CODEMODE_RUNNER. Else it checks that docker or podman is in
     * PATH, runs the engine script of codemode/runner-process (the image
     * takes its static musl engine), builds the image with the image script,
     * runs `return 1`, and writes CODEMODE_RUNNER only when that works. A
     * failure in a step exits 1 and writes nothing.
     */
    protected function sandbox(RunnerManager $manager, Scripts $scripts, Driver $driver): int
    {
        $given = $this->scriptArgs();

        if ($given === [] && $this->works($manager, 'sandbox')) {
            $this->components->info('The sandbox runner works. The image is installed.');
            $this->writeEnv([self::RUNNER_ENV => 'sandbox']);
            $this->next('php artisan codemode:runners');

            return self::SUCCESS;
        }

        $provider = $this->block($manager, 'sandbox')['provider'] ?? 'docker';
        $provider = is_string($provider) ? $provider : 'docker';

        // The runner uses the provider of the block. An image that only another provider has does
        // not help it, and the check after the build would use the provider of the block.
        foreach ($given as $arg) {
            if (str_starts_with($arg, '--provider=') && ($other = substr($arg, strlen('--provider='))) !== $provider) {
                $this->components->error("The sandbox runner uses {$provider} (the provider of the sandbox block), and the arguments name --provider={$other}.");
                $this->line("  To use {$other}, set CODEMODE_SANDBOX_PROVIDER={$other}, then run php artisan codemode:install sandbox again.");
                $this->line('  '.self::RUNNER_ENV.' is not written.');

                return self::FAILURE;
            }
        }

        if (! $this->sandboxProvider($provider)) {
            return self::FAILURE;
        }

        // With --engine=<path>, the image script takes that engine: no engine step.
        $ownEngine = array_filter($given, fn (string $arg): bool => str_starts_with($arg, '--engine='));

        if ($ownEngine === [] && ! $this->sandboxEngine($manager, $scripts)) {
            return self::FAILURE;
        }

        $args = $given !== [] ? $given : ['--build'];

        // The script builds with docker when no --provider is given: give it the provider of the block.
        if (array_filter($args, fn (string $arg): bool => str_starts_with($arg, '--provider=')) === []) {
            $args[] = '--provider='.$provider;
        }

        if (! $this->runScript($scripts, (string) $driver->setupScript, $args)) {
            $this->line('  '.self::RUNNER_ENV.' is not written.');

            return self::FAILURE;
        }

        // The script builds the image of the package version. The block can name another image.
        $cause = $this->runCause($manager, 'sandbox');

        if ($cause !== null) {
            $image = $this->block($manager, 'sandbox')['image'] ?? null;
            $this->components->error('The image is built, but "'.RunnersCommand::PROGRAM.'" does not run on the sandbox runner.');
            $this->line("  cause: {$cause}");

            if (is_string($image) && $image !== '' && $image !== self::sandboxTag()) {
                $this->line("  The sandbox block names the image {$image} (CODEMODE_SANDBOX_IMAGE). The script builds the image of this package version. Make them the same.");
            }
            $this->line('  '.self::RUNNER_ENV.' is not written.');

            return self::FAILURE;
        }

        $this->writeEnv([self::RUNNER_ENV => 'sandbox']);
        $this->next('php artisan codemode:runners');

        return self::SUCCESS;
    }

    /** The image tag that the image script builds (CodeMode\Sandbox\Image::TAG), or null without the package. */
    protected static function sandboxTag(): ?string
    {
        $constant = 'CodeMode\Sandbox\Image::TAG';

        return class_exists('CodeMode\Sandbox\Image') && defined($constant) ? (string) constant($constant) : null;
    }

    /**
     * Is the provider of the sandbox install (docker or podman) in PATH? When
     * it is not: an error text with the next step, and false. Another
     * provider value goes on: the image script refuses it.
     */
    protected function sandboxProvider(string $provider): bool
    {
        $providers = ['docker', 'podman'];

        if (! in_array($provider, $providers, true)) {
            return true;
        }

        $finder = new ExecutableFinder;

        if ($finder->find($provider) !== null) {
            return true;
        }

        $other = $provider === 'docker' ? 'podman' : 'docker';

        if ($finder->find($other) !== null) {
            $this->components->error("The sandbox runner uses {$provider}, and {$provider} is not in PATH.");
            $this->line("  {$other} is in PATH. To use it, set CODEMODE_SANDBOX_PROVIDER={$other}, then run this command again.");
        } else {
            $this->components->error('The sandbox runner needs docker or podman, and neither is in PATH.');
            $this->line('  Install docker or podman, then run this command again.');
        }
        $this->line('  '.self::RUNNER_ENV.' is not written.');

        return false;
    }

    /**
     * The engine step of the sandbox install: the engine script of
     * codemode/runner-process with no arguments, as codemode:install process
     * runs it. It installs the static musl engine that the image takes, or
     * downloads nothing when the engine of this version is in place.
     */
    protected function sandboxEngine(RunnerManager $manager, Scripts $scripts): bool
    {
        $process = $manager->drivers()->find('process');

        if ($process === null || ! $process->installed || $process->setupScript === null) {
            $this->components->error('The sandbox image needs the engine of codemode/runner-process, and that package is not installed.');
            $this->line('  Run: composer require codemode/runner-process');
            $this->line('  '.self::RUNNER_ENV.' is not written.');

            return false;
        }

        $this->components->info('The sandbox image needs the static musl engine of codemode/runner-process. The engine script installs it first.');
        $output = '';

        if ($this->runScript($scripts, $process->setupScript, [], $output)) {
            return true;
        }

        // The script names --from=<file> when a local file can help (no release asset, no network).
        $this->line(str_contains($output, '--from=')
            ? '  Install the engine with php artisan codemode:install process -- --from=<path>, then run php artisan codemode:install sandbox again.'
            : '  Install the engine with php artisan codemode:install process, then run php artisan codemode:install sandbox again.');
        $this->line('  '.self::RUNNER_ENV.' is not written.');

        return false;
    }

    protected function workerd(Scripts $scripts, Driver $driver): int
    {
        $script = (string) $driver->setupScript;

        if (! $this->runScript($scripts, $script, ['--install', ...$this->scriptArgs()])) {
            return self::FAILURE;
        }

        $values = [self::RUNNER_ENV => 'workerd'];
        $env = $this->envFile();

        if ($this->option('socket')) {
            $socket = $this->socketUrl();

            if ($socket === null) {
                $this->components->error('The socket path is longer than '.self::MAX_SOCKET_PATH.' bytes.');
                $this->line('  Path: '.StartCommand::socketPath($this->laravel->storagePath()));
                $this->line('  Set '.self::WORKERD_URL_ENV.' to a shorter unix:// path.');

                return self::FAILURE;
            }
            $values[self::WORKERD_URL_ENV] = $socket;
        }

        $outside = $this->outside($env, self::WORKERD_BWRAP_ENV);

        if ($this->option('no-bwrap')) {
            $values[self::WORKERD_BWRAP_ENV] = 'false';
            $this->components->info('bwrap is off (--no-bwrap): workerd runs with no outer sandbox.');
        } elseif ($outside !== null && self::envBool($outside) === null) {
            $this->components->error(self::WORKERD_BWRAP_ENV.' must be true or false. It is '.var_export($outside, true).' (set outside the env file).');

            return self::FAILURE;
        } elseif ($outside !== null && self::envBool($outside) === false) {
            // The value from outside wins over the env file: obey it.
            $values[self::WORKERD_BWRAP_ENV] = 'false';
            $this->components->info('bwrap is off ('.self::WORKERD_BWRAP_ENV."={$outside} is set outside the env file): workerd runs with no outer sandbox.");
        } else {
            $reason = $this->bwrapReason($scripts, $script, $env, $values);

            if ($reason === null) {
                $values[self::WORKERD_BWRAP_ENV] = 'true';
                $this->components->info('bwrap is on: codemode:start runs workerd in bwrap (Linux namespaces, no network).');
            } elseif ($outside === null && $this->input->isInteractive() && $this->hasTerminal()) {
                $values[self::WORKERD_BWRAP_ENV] = 'false';
                $this->components->warn("bwrap is off: {$reason}. workerd runs with no outer sandbox.");
                $this->longSocketLine();
            } else {
                return $this->bwrapFailure($env, $reason, $outside);
            }
        }

        // A value from outside the env file wins over the line that this
        // command writes. Say so, and never for the token.
        foreach ([self::WORKERD_URL_ENV, self::WORKERD_BWRAP_ENV] as $name) {
            $value = $this->outside($env, $name);

            if ($value === null || ! isset($values[$name])) {
                continue;
            }

            // The bwrap setting is compared by value: 1 from outside and the line true agree.
            $same = $name === self::WORKERD_BWRAP_ENV
                ? self::envBool($value) !== null && self::envBool($value) === self::envBool($values[$name])
                : strtolower($value) === strtolower($values[$name]);

            if (! $same) {
                $this->components->warn("{$name} is set outside the env file. Its value there ({$value}) wins over the line {$name}={$values[$name]} of the env file. Change it where it is set.");
            }
        }

        if (! array_key_exists('bwrap', $this->block($this->laravel->make(RunnerManager::class), 'workerd'))) {
            // A config file that was published before the bwrap setting.
            $this->components->warn("The workerd block of config/codemode.php has no 'bwrap' key, so codemode:start does not read ".self::WORKERD_BWRAP_ENV.". Add 'bwrap' => env('".self::WORKERD_BWRAP_ENV."'), to the workerd block.");
        }

        if (! $env->exists()) {
            $this->noEnvFile($env, [
                ...array_map(fn (string $k, string $v): string => "{$k}={$v}", array_keys($values), $values),
                self::WORKERD_TOKEN_ENV.'=<'.(self::TOKEN_BYTES * 2).' random hex characters>',
            ]);
            $this->next('php artisan codemode:start');

            return self::SUCCESS;
        }

        $current = $env->get(self::WORKERD_TOKEN_ENV);
        $newToken = $current === null || $current === '' || $this->option('force');

        if ($newToken) {
            $values[self::WORKERD_TOKEN_ENV] = bin2hex(random_bytes(self::TOKEN_BYTES));
        }

        $this->writeEnv($values, $env);

        // The token itself is never printed.
        $this->line('  '.self::WORKERD_TOKEN_ENV.': '.($newToken
            ? 'a new token of '.(self::TOKEN_BYTES * 2).' characters (written to '.basename($env->path).')'
            : 'set, kept. --force makes a new one.'));

        $this->next('php artisan codemode:start');

        return self::SUCCESS;
    }

    /**
     * cloudflare. A URL and a token are set: one GET /health with the token
     * checks them. Else, at a terminal, the command offers the deploy: it
     * finds wrangler, reads the account, asks the Worker name (until no
     * Worker of the account has it) and the daily cap, says what the deploy
     * does, and runs the deploy script after a yes (default no). With no
     * terminal or with --no-interaction it never deploys: it prints the
     * steps and exits 1, because the runner is not installed. It never
     * prints the account ID (only its first 6 characters), the URL or the
     * token.
     */
    protected function cloudflare(RunnerManager $manager, Scripts $scripts, Driver $driver): int
    {
        $env = $this->envFile();
        $block = $this->cloudflareEnvLines($this->block($manager, 'cloudflare'), $env);

        if (self::filled($block['url'] ?? null) && self::filled($block['token'] ?? null)) {
            return $this->cloudflareCheck($manager, $driver, $block, $env);
        }

        $name = $this->cloudflareName($env);

        if (! $this->input->isInteractive() || ! $this->hasTerminal()) {
            // Exit 1: a deploy script must not take "not deployed" for "installed".
            $this->components->error('The Worker is not deployed: the env file has no '.CloudflareSetup::URL_ENV.' and '.CloudflareSetup::TOKEN_ENV.'. With no terminal or with --no-interaction, this command does not deploy. A deploy makes a public Worker on your Cloudflare account. It needs the Workers Paid plan, and each run costs money.');
            $this->line('  '.self::RUNNER_ENV.' is not written.');
            $this->cloudflareCommand($name, $env);

            return self::FAILURE;
        }

        return $this->cloudflareDeploy($manager, $scripts, $driver, $block, $env, $name);
    }

    /**
     * With a cached config, the app reads the env file only after the next
     * php artisan config:cache. A deploy or a new token changes the env file
     * first: this command then checks the URL and the token of the env file,
     * not the old ones of the cached config, and names config:cache.
     *
     * @param  array<string, mixed>  $block
     * @return array<string, mixed>
     */
    protected function cloudflareEnvLines(array $block, EnvFile $env): array
    {
        if (! $this->laravel->configurationIsCached() || ! $env->exists()) {
            return $block;
        }

        $other = false;

        foreach (['url' => CloudflareSetup::URL_ENV, 'token' => CloudflareSetup::TOKEN_ENV] as $key => $name) {
            $value = $env->get($name);

            if (self::filled($value) && $value !== ($block[$key] ?? null)) {
                $block[$key] = $value;
                $other = true;
            }
        }

        if ($other) {
            $this->configStale = true;
            $this->components->warn('The config is cached, and the env file has another '.CloudflareSetup::URL_ENV.' or '.CloudflareSetup::TOKEN_ENV.' than the cached config. This command checks the lines of the env file. The app reads them only after php artisan config:cache.');
        }

        return $block;
    }

    /**
     * The deploy command, in two steps, and the next step. The account ID is
     * a word to replace: run word for word, the deploy fails with no effect.
     */
    protected function cloudflareCommand(string $name, EnvFile $env): void
    {
        $this->line('  To deploy the Worker:');
        $this->line('    1. Get your account ID: wrangler whoami (log in first with wrangler login).');
        $this->line('    2. Run, with your account ID in place of ACCOUNT_ID:');
        $this->line('       CLOUDFLARE_ACCOUNT_ID=ACCOUNT_ID '.CloudflareSetup::command($name, $env->path));
        $this->line('  It writes '.CloudflareSetup::URL_ENV.', '.CloudflareSetup::TOKEN_ENV.' and '.CloudflareSetup::WORKER_ENV.' to the env file. --daily-cap N sets the daily cap of Dynamic Worker starts (default '.CloudflareSetup::DEFAULT_DAILY_CAP.').');
        $this->next('php artisan codemode:install cloudflare (it checks the Worker and sets '.self::RUNNER_ENV.'=cloudflare)');
    }

    /** The Worker name of the env file, else of its URL, else the default name of the deploy script. */
    protected function cloudflareName(EnvFile $env): string
    {
        $worker = $env->exists() ? $env->get(CloudflareSetup::WORKER_ENV) : null;
        $worker = self::filled($worker) ? $worker : Env::get(CloudflareSetup::WORKER_ENV);

        if (is_string($worker) && preg_match(self::WORKER_NAME, $worker) === 1) {
            return $worker;
        }

        return CloudflareSetup::workerName($env->exists() ? $env->get(CloudflareSetup::URL_ENV) : null) ?? CloudflareSetup::DEFAULT_NAME;
    }

    /** @param  array<string, mixed>  $block */
    protected function cloudflareDeploy(RunnerManager $manager, Scripts $scripts, Driver $driver, array $block, EnvFile $env, string $name): int
    {
        $wrangler = $this->findWrangler();

        if ($wrangler === null) {
            $this->components->error('wrangler is not found: not in WRANGLER, not on PATH, and not in node_modules/.bin of the app.');
            $this->line('  Install it: npm install --save-dev wrangler (4.156 or later). Or set WRANGLER to its path.');

            return self::FAILURE;
        }

        $version = $this->wranglerVersion($wrangler);

        if ($version === null || version_compare($version, self::MIN_WRANGLER, '<')) {
            $this->components->error($version === null
                ? 'wrangler --version gives no version. The deploy needs wrangler '.self::MIN_WRANGLER.' or later.'
                : "wrangler {$version} is too old. The deploy needs wrangler ".self::MIN_WRANGLER.' or later (npm install --save-dev wrangler@latest).');

            return self::FAILURE;
        }

        $account = $this->cloudflareAccount($wrangler);

        if ($account === null) {
            return self::FAILURE;
        }
        [$accountId] = $account;

        $name = $this->cloudflareWorkerName($wrangler, $accountId, $name);

        if ($name === null) {
            return self::FAILURE;
        }

        // The default is a placeholder, not a prefilled value: typed text is the whole value.
        $default = (string) CloudflareSetup::DEFAULT_DAILY_CAP;
        $cap = trim((string) text('Daily cap: Dynamic Worker starts in one UTC day', placeholder: $default, hint: "Empty: {$default}."));
        $cap = $cap === '' ? $default : $cap;

        if (preg_match('/^[0-9]+$/', $cap) !== 1) {
            $this->components->error("The daily cap {$cap} is not a whole number.");

            return self::FAILURE;
        }

        $this->newLine();
        $this->line('  The deploy:');
        // A short form of the ID: the name of a personal account is the login email.
        $this->line("  - makes a public Worker named {$name} on the Cloudflare account with the ID ".substr($accountId, 0, 6).'... The account needs the Workers Paid plan.');
        $this->line("  - costs money for each run: each run starts a Dynamic Worker, and Cloudflare bills it. The daily cap stops the runs after {$cap} starts in one UTC day.");
        $this->line("  - writes the URL and a new token of the Worker to {$env->path}. If a Worker named {$name} is on the account and the env file does not hold it, the deploy stops.");

        if (! confirm('Deploy the Worker now?', default: false)) {
            $this->components->info('Nothing was deployed.');
            $this->cloudflareCommand($name, $env);

            return self::SUCCESS;
        }

        if (! $this->runDeployScript($scripts, $wrangler, $accountId, ['--name', $name, '--daily-cap', $cap, '--env-file', $env->path])) {
            return self::FAILURE;
        }
        $this->envChanged = true;

        $env = new EnvFile($env->path);
        $url = $env->get(CloudflareSetup::URL_ENV);
        $token = $env->get(CloudflareSetup::TOKEN_ENV);

        if (! self::filled($url) || ! self::filled($token)) {
            $this->components->error("The deploy wrote no URL and token to {$env->path}.");

            return self::FAILURE;
        }

        return $this->cloudflareCheck($manager, $driver, ['driver' => 'cloudflare', ...$block, 'url' => $url, 'token' => $token], $env, afterDeploy: true);
    }

    /**
     * Asks the Worker name until it is a name that no Worker of the account
     * has. The default name is a placeholder: an empty answer takes it.
     * Null after an error text (a name that is not valid).
     *
     * @param  list<string>  $wrangler
     */
    protected function cloudflareWorkerName(array $wrangler, string $accountId, string $default): ?string
    {
        while (true) {
            $name = trim((string) text('Worker name (it must start with codemode-)', placeholder: $default, hint: "Empty: {$default}."));
            $name = $name === '' ? $default : $name;

            if (preg_match(self::WORKER_NAME, $name) !== 1 || strlen($name) > 63) {
                $this->components->error("The Worker name {$name} is not valid: it must start with codemode-, and hold only lowercase letters, digits and - (at most 63 characters).");

                return null;
            }

            $exists = $this->workerExists($wrangler, $accountId, $name);

            if ($exists === false) {
                return $name;
            }

            if ($exists === null) {
                $this->components->warn("Cannot check whether a Worker named {$name} is on the account. The deploy checks it again, and stops if it is.");

                return $name;
            }

            $this->components->warn("A Worker named {$name} is on the account already. It can serve another app, and a deploy would write over it. Give another name.");
        }
    }

    /**
     * Is a Worker of this name on the account? `wrangler deployments list`,
     * as the deploy script asks it. Null when wrangler gives no clear
     * answer. Its output is not printed: it can hold account data.
     *
     * @param  list<string>  $wrangler
     */
    protected function workerExists(array $wrangler, string $accountId, string $name): ?bool
    {
        // An empty folder: wrangler reads no config of the app and writes nothing there.
        $dir = sys_get_temp_dir().'/codemode-check-'.bin2hex(random_bytes(6));
        @mkdir($dir, 0o700);

        try {
            $result = Process::path(is_dir($dir) ? $dir : $this->laravel->basePath())
                ->timeout(120)
                ->env(['CLOUDFLARE_ACCOUNT_ID' => $accountId, 'WRANGLER_HIDE_BANNER' => 'true', 'FORCE_COLOR' => '0', 'NO_COLOR' => '1'])
                ->run([...$wrangler, 'deployments', 'list', '--name', $name]);
        } finally {
            (new Filesystem)->deleteDirectory($dir);
        }

        if ($result->successful()) {
            return true;
        }

        return str_contains($result->output().$result->errorOutput(), '[code: 10007]') ? false : null;
    }

    /**
     * Runs the deploy script with the account ID and the wrangler command in
     * its environment, not in its arguments.
     *
     * @param  list<string>  $wrangler
     * @param  list<string>  $args
     */
    protected function runDeployScript(Scripts $scripts, array $wrangler, string $accountId, array $args): bool
    {
        $env = ['CLOUDFLARE_ACCOUNT_ID' => $accountId];

        // The script splits WRANGLER at spaces: a path with a space goes through PATH.
        if (count($wrangler) === 1 && str_contains($wrangler[0], ' ')) {
            $env['PATH'] = dirname($wrangler[0]).PATH_SEPARATOR.(string) getenv('PATH');
            $env['WRANGLER'] = basename($wrangler[0]);
        } else {
            $env['WRANGLER'] = implode(' ', $wrangler);
        }

        $this->components->info('Running vendor/bin/'.CloudflareSetup::SCRIPT.' '.implode(' ', $args).'.');

        $result = Process::path($this->laravel->basePath())
            ->forever()
            ->env($env)
            ->start($scripts->command(CloudflareSetup::SCRIPT, $args), fn (string $type, string $output) => $this->output->write($output))
            ->wait();

        if (! $result->successful()) {
            $this->components->error('vendor/bin/'.CloudflareSetup::SCRIPT." failed (exit status {$result->exitCode()}). Its output above says what changed on the account and in the env file. ".self::RUNNER_ENV.' is not written.');

            return false;
        }

        return true;
    }

    /**
     * The wrangler command: WRANGLER (split at spaces, as the deploy script
     * does), then wrangler on PATH, then node_modules/.bin/wrangler of the app.
     *
     * @return list<string>|null
     */
    protected function findWrangler(): ?array
    {
        $raw = Env::get('WRANGLER');

        if (is_string($raw) && trim($raw) !== '') {
            $parts = preg_split('/\s+/', trim($raw)) ?: [];
            $first = $parts[0] ?? '';
            $path = str_contains($first, '/') ? (is_file($first) && is_executable($first) ? $first : null) : (new ExecutableFinder)->find($first);

            return $path === null ? null : [$path, ...array_slice($parts, 1)];
        }

        $path = (new ExecutableFinder)->find('wrangler');

        if ($path !== null) {
            return [$path];
        }

        $local = $this->laravel->basePath('node_modules/.bin/wrangler');

        return is_file($local) && is_executable($local) ? [$local] : null;
    }

    /** @param  list<string>  $wrangler */
    protected function wranglerVersion(array $wrangler): ?string
    {
        $result = Process::path($this->laravel->basePath())->timeout(120)->run([...$wrangler, '--version']);

        return $result->successful() && preg_match('/(\d+\.\d+\.\d+)/', $result->output(), $m) === 1 ? $m[1] : null;
    }

    /**
     * The account ID and a name to show: CLOUDFLARE_ACCOUNT_ID, else the
     * accounts of `wrangler whoami --json` (a choice when there are more
     * than one). Null after an error text.
     *
     * @param  list<string>  $wrangler
     * @return array{string, string}|null
     */
    protected function cloudflareAccount(array $wrangler): ?array
    {
        $id = Env::get('CLOUDFLARE_ACCOUNT_ID');

        if (is_string($id) && $id !== '') {
            return [$id, 'of CLOUDFLARE_ACCOUNT_ID'];
        }

        $result = Process::path($this->laravel->basePath())->timeout(120)->run([...$wrangler, 'whoami', '--json']);
        $text = $result->output();
        $data = json_decode((string) substr($text, (int) strpos($text, '{'), strrpos($text, '}') === false ? 0 : (int) strrpos($text, '}') - (int) strpos($text, '{') + 1), true);

        if (! $result->successful() || ! is_array($data) || ($data['loggedIn'] ?? null) !== true) {
            $this->components->error('wrangler is not logged in. Run wrangler login, then run php artisan codemode:install cloudflare again.');

            return null;
        }

        $accounts = [];

        foreach (is_array($data['accounts'] ?? null) ? $data['accounts'] : [] as $account) {
            if (is_array($account) && is_string($account['id'] ?? null) && $account['id'] !== '') {
                $label = is_string($account['name'] ?? null) && $account['name'] !== '' ? $account['name'] : 'account '.(count($accounts) + 1);
                $label = isset($accounts[$label]) ? $label.' ('.(count($accounts) + 1).')' : $label;
                $accounts[$label] = $account['id'];
            }
        }

        if ($accounts === []) {
            $this->components->error('wrangler whoami lists no account. Log in with an account that has the Workers Paid plan: wrangler login.');

            return null;
        }

        $label = count($accounts) === 1 ? (string) array_key_first($accounts) : (string) select('Which Cloudflare account?', array_map('strval', array_keys($accounts)));

        return [$accounts[$label], $label];
    }

    /**
     * One GET /health with the token. On success it reports the loader
     * version and the day's count and cap, and writes CODEMODE_RUNNER. On a
     * refused token, another loader version or no answer it exits 1 with the
     * reason and the next step, and writes nothing.
     *
     * @param  array<string, mixed>  $block
     */
    protected function cloudflareCheck(RunnerManager $manager, Driver $driver, array $block, EnvFile $env, bool $afterDeploy = false): int
    {
        try {
            $runner = $manager->drivers()->factory($driver)->make($block);
        } catch (Throwable $e) {
            $this->components->error('The cloudflare block is not valid: '.$e->getMessage());

            return self::FAILURE;
        }

        if (! method_exists($runner, 'check')) {
            // An older codemode/runner-cloudflare: it has no check.
            $this->components->info('The cloudflare runner has a URL and a token. This version of codemode/runner-cloudflare cannot check them.');
            $this->writeEnv([self::RUNNER_ENV => 'cloudflare'], $env);
            $this->next('php artisan codemode:runners');

            return self::SUCCESS;
        }

        // After a deploy, the new workers.dev URL and the new token secret take
        // some seconds to work. Until then the Worker does not answer, has no
        // token (503) or refuses the new token (401). Found on a real account.
        $tries = $afterDeploy ? self::CHECK_TRIES_AFTER_DEPLOY : 1;

        for ($try = 1; ; $try++) {
            /** @var array{status: string, httpCode: int, version: ?string, count: ?int, cap: ?int, detail: string} $check */
            $check = $runner->check();

            if ($try >= $tries || ! in_array($check['status'], ['unreachable', 'other', 'no_token', 'auth'], true)) {
                break;
            }
            $this->pause();
        }

        if ($afterDeploy && in_array($check['status'], ['no_token', 'auth'], true)) {
            $this->components->error("The Worker is deployed, but it does not take the new token yet (HTTP {$check['httpCode']}).");
            $this->line('  A new token can take a minute to work. Do not deploy again. Run: php artisan codemode:install cloudflare');
            $this->line('  '.self::RUNNER_ENV.' is not written.');

            return self::FAILURE;
        }

        $name = CloudflareSetup::storedName($block['url'] ?? null, $env->path);

        switch ($check['status']) {
            case 'ok':
                $this->components->info('The Worker answers: loader '.$check['version'].', daily cap '.($check['count'] ?? '?').' of '.($check['cap'] ?? '?').' Dynamic Worker starts today (UTC).');
                if (is_int($check['count']) && is_int($check['cap']) && $check['count'] >= $check['cap']) {
                    $this->components->warn('The daily cap is reached: the Worker refuses every run until 00:00 UTC.');
                    foreach (CloudflareSetup::faultLines(RunnerFault::Capacity, $block, $env->path, CloudflareSetup::DAILY_CAP_TEXT) as $line) {
                        $this->line("  {$line}");
                    }
                }
                $this->writeEnv([self::RUNNER_ENV => 'cloudflare'], $env);
                $this->next('php artisan codemode:runners');

                return self::SUCCESS;
            case 'auth':
                $this->components->error("The Worker refuses the token (HTTP {$check['httpCode']}).");
                $lines = [self::NEW_TOKEN_HINT, ...CloudflareSetup::faultLines(RunnerFault::Auth, $block, $env->path)];
                break;
            case 'version':
                $this->components->error(ucfirst($check['detail']).'.');
                $lines = CloudflareSetup::faultLines(RunnerFault::Misconfigured, $block, $env->path);
                break;
            case 'no_token':
                $this->components->error('The Worker has no RUNNER_TOKEN secret, so it refuses every run.');
                $lines = [self::NEW_TOKEN_HINT, ...CloudflareSetup::noTokenLines($name, $env->path)];
                break;
            case 'unreachable':
                $this->components->error("The Worker does not answer GET /health: {$check['detail']}.");
                $lines = ['Check '.CloudflareSetup::URL_ENV.' and the network. After a first deploy, the workers.dev URL can take a minute to answer: then run php artisan codemode:install cloudflare again.'];
                break;
            default:
                $this->components->error("The URL does not answer as a code mode Worker: {$check['detail']}.");
                $lines = ['Check '.CloudflareSetup::URL_ENV.': it is the URL that vendor/bin/'.CloudflareSetup::SCRIPT.' writes.'];
        }

        foreach ($lines as $line) {
            $this->line("  {$line}");
        }
        $this->line('  '.self::RUNNER_ENV.' is not written.');

        return self::FAILURE;
    }

    /** A value that is a string and not blank. */
    protected static function filled(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }

    protected function thirdParty(DriverRegistry $registry, Scripts $scripts, Driver $driver): int
    {
        $install = $registry->hook($driver->name, DriverRegistry::INSTALL_KEY);

        if ($install !== null && ! $this->runScript($scripts, $install, $this->scriptArgs())) {
            return self::FAILURE;
        }

        $this->writeEnv([self::RUNNER_ENV => $driver->name]);
        $this->next($registry->hook($driver->name, DriverRegistry::START_KEY) !== null ? 'php artisan codemode:start' : 'php artisan codemode:runners');

        return self::SUCCESS;
    }

    /**
     * The package of a runner is missing: print the composer line. In an
     * interactive terminal, offer to run Composer, and go on in a new PHP
     * process, because this process cannot load the new classes.
     */
    protected function notInstalled(Driver $driver, string $name): int
    {
        if ($driver->source !== Driver::FIXED || $driver->package === null) {
            $this->components->error("The package {$driver->package} declares the runner {$driver->name}, but its factory class ".($driver->factory ?? '(none)').' does not exist.');

            return self::FAILURE;
        }

        // Ask only a person at a terminal. Without a terminal, a prompt gives
        // its default (yes) without asking.
        if ($this->input->isInteractive() && $this->hasTerminal() && confirm("Install {$driver->package} with Composer?", default: true)) {
            if (! $this->composerRequire($driver->package)) {
                $this->components->error("composer require {$driver->package} failed.");

                return self::FAILURE;
            }

            return $this->again($name);
        }

        $this->components->error("The {$driver->name} runner needs the package {$driver->package}.");
        $this->line("  Run: composer require {$driver->package}");

        return self::FAILURE;
    }

    /** The wait between two checks of a Worker after a deploy. */
    protected function pause(): void
    {
        sleep(self::CHECK_PAUSE_SECONDS);
    }

    /** Is stdin a terminal? Only stdin decides, also when APP_ENV is testing. */
    protected function hasTerminal(): bool
    {
        return defined('STDIN') && stream_isatty(STDIN);
    }

    protected function composerRequire(string $package): bool
    {
        $composer = (string) $this->option('composer');
        $command = $composer === 'global' ? ['composer', 'require', $package] : [PHP_BINARY, $composer, 'require', $package];

        return Process::path($this->laravel->basePath())
            ->forever()
            ->start($command, fn (string $type, string $output) => $this->output->write($output))
            ->wait()
            ->successful();
    }

    /**
     * Runs this command again in a new PHP process. With --no-interaction:
     * the new process never runs Composer, so when the package is still
     * missing, it prints the composer line and exits 1.
     */
    protected function again(string $name): int
    {
        $command = [PHP_BINARY, defined('ARTISAN_BINARY') ? ARTISAN_BINARY : $this->laravel->basePath('artisan'), 'codemode:install', $name, '--no-interaction'];

        foreach (['force', 'socket', 'no-bwrap'] as $option) {
            if ($this->option($option)) {
                $command[] = "--{$option}";
            }
        }

        $args = $this->scriptArgs();

        if ($args !== []) {
            $command = [...$command, '--', ...$args];
        }

        $result = Process::path($this->laravel->basePath())
            ->forever()
            ->start($command, fn (string $type, string $output) => $this->output->write($output))
            ->wait();

        return (int) $result->exitCode();
    }

    /**
     * Runs a vendor/bin script and shows its output.
     *
     * @param  list<string>  $args
     * @param  string  $output  gets the output of the script
     */
    protected function runScript(Scripts $scripts, string $script, array $args, string &$output = ''): bool
    {
        $this->components->info("Running vendor/bin/{$script}".($args === [] ? '' : ' '.implode(' ', $args)).'.');

        $result = Process::path($this->laravel->basePath())
            ->forever()
            ->start($scripts->command($script, $args), function (string $type, string $text) use (&$output) {
                $output .= $text;
                $this->output->write($text);
            })
            ->wait();

        // A fake process of a test gives its output only to the result.
        $output = $output !== '' ? $output : $result->output().$result->errorOutput();

        if (! $result->successful()) {
            $this->components->error("vendor/bin/{$script} failed (exit status {$result->exitCode()}).");

            return false;
        }

        return true;
    }

    /**
     * Why bwrap cannot be on, or null when it can. bwrap needs a unix socket:
     * a URL that is set (in the env file, or in the config from outside the
     * env file) stays, and a TCP URL keeps bwrap off. With no URL set, the
     * install picks the unix socket under storage when bwrap can run.
     *
     * @param  array<string, string>  $values  the env lines to write; gets the socket URL
     */
    protected function bwrapReason(Scripts $scripts, string $script, EnvFile $env, array &$values): ?string
    {
        // A URL from outside the env file wins over a line of it, also over --socket.
        $outside = $this->outside($env, self::WORKERD_URL_ENV);
        $url = $outside ?? $values[self::WORKERD_URL_ENV] ?? $this->workerdUrl($env);

        if ($url !== null && ! str_starts_with($url, 'unix://')) {
            return Bwrap::tcpReason(self::WORKERD_URL_ENV, $url, $outside !== null);
        }

        if ($url !== null && ($reason = Bwrap::socketReason(self::WORKERD_URL_ENV, substr($url, strlen('unix://')))) !== null) {
            return $reason;
        }

        $reason = Bwrap::check($scripts, $script, $this->laravel->basePath());

        if ($reason !== null || $url !== null) {
            return $reason;
        }

        $socket = $this->socketUrl();

        if ($socket === null) {
            // Not the path in the reason: a console component cuts the base path out of it.
            $this->longSocket = StartCommand::socketPath($this->laravel->storagePath());

            return 'the socket path under storage is '.strlen($this->longSocket).' bytes, longer than '.self::MAX_SOCKET_PATH.' bytes, and bwrap needs a unix socket. Set '.self::WORKERD_URL_ENV.' to a shorter unix:// path';
        }
        $values[self::WORKERD_URL_ENV] = $socket;

        return null;
    }

    /**
     * bwrap cannot be on, and no person is at a terminal (or the setting
     * true is set outside the env file): the install fails. It writes no env
     * line, but a setting that says on becomes blank.
     */
    protected function bwrapFailure(EnvFile $env, string $reason, ?string $outsideOn = null): int
    {
        $this->components->error("bwrap cannot be on: {$reason}.");
        $this->longSocketLine();
        $this->line($outsideOn !== null
            ? '  '.self::WORKERD_BWRAP_ENV."={$outsideOn} is set outside the env file, so the install cannot turn bwrap off. Set it to false where it is set, or run php artisan codemode:install workerd --no-bwrap."
            : '  With no terminal or with --no-interaction, codemode:install fails when bwrap cannot be on.');

        if ($outsideOn === null) {
            $this->line(match (true) {
                Bwrap::socketFixes(self::WORKERD_URL_ENV, $reason) => '  To use a unix socket, run php artisan codemode:install workerd --socket. To install with bwrap off, run php artisan codemode:install workerd --no-bwrap.',
                str_starts_with($reason, self::WORKERD_URL_ENV.' is set outside the env file') => '  To use a unix socket, set '.self::WORKERD_URL_ENV.' to a unix:// path where it is set. To install with bwrap off, run php artisan codemode:install workerd --no-bwrap.',
                default => '  To install with bwrap off, run php artisan codemode:install workerd --no-bwrap.',
            });
        }

        $old = $env->exists() ? $env->get(self::WORKERD_BWRAP_ENV) : null;

        if ($old !== null && $old !== '' && self::envBool($old) !== false) {
            $env->set([self::WORKERD_BWRAP_ENV => '']);
            $this->line('  '.self::WORKERD_BWRAP_ENV.'= (written to '.basename($env->path).': it said '.$old.')');
        }

        return self::FAILURE;
    }

    /** The full socket path when it is too long, on a plain line. */
    protected function longSocketLine(): void
    {
        if ($this->longSocket !== null) {
            // A plain line: a console component would cut the base path out of it.
            $this->line("  Path: {$this->longSocket}");
        }
    }

    /**
     * The value of $name from outside the env file: a process env var, or a
     * value of the host. It wins over the line of the env file (the env
     * loader does not replace a value that is already set). Null when the
     * name has no value, or when the value is the one of the env file.
     */
    /**
     * The boolean that an env value gives (rule 14.6), or null when it is not
     * a boolean setting. env() turns true, (true), false and (false) into a
     * bool in any case, and keeps 1 and 0 as strings: BooleanSetting reads both.
     */
    protected static function envBool(string $value): ?bool
    {
        return BooleanSetting::tryFrom(match (strtolower($value)) {
            'true', '(true)' => true,
            'false', '(false)' => false,
            default => $value,
        });
    }

    protected function outside(EnvFile $env, string $name): ?string
    {
        $value = Env::getRepository()->get($name);

        if (! is_string($value) || $value === '') {
            return null;
        }

        return $env->exists() && $env->get($name) === $value ? null : $value;
    }

    /**
     * The workerd URL that is set: the env file line, else the config value
     * when it is not the default (an env value from outside the file, or a
     * published config). Null when no URL is set.
     */
    protected function workerdUrl(EnvFile $env): ?string
    {
        $line = $env->exists() ? $env->get(self::WORKERD_URL_ENV) : null;

        if ($line !== null && $line !== '') {
            return $line;
        }

        $url = $this->block($this->laravel->make(RunnerManager::class), 'workerd')['url'] ?? null;

        return is_string($url) && $url !== '' && $url !== Config::DEFAULTS['runners']['workerd']['url'] ? $url : null;
    }

    /** The unix socket URL under storage, or null when the path is too long. */
    protected function socketUrl(): ?string
    {
        $socket = StartCommand::socketPath($this->laravel->storagePath());

        return strlen($socket) > self::MAX_SOCKET_PATH ? null : "unix://{$socket}";
    }

    /** Does `return 1` run on the runner? */
    /** Why `return 1` does not run on the runner, or null when it runs. */
    protected function runCause(RunnerManager $manager, string $name): ?string
    {
        try {
            $manager->purge($name);
            $result = $manager->runner($name)->run(RunnersCommand::PROGRAM, new EmptyBridge, $manager->settings()->limits, Inputs::now());

            return $result->ok && $result->json === '1'
                ? null
                : 'the program gave '.($result->ok ? "the value {$result->json}" : "{$result->error?->type->value}: {$result->error?->message}");
        } catch (Throwable $e) {
            return $e->getMessage();
        } finally {
            $manager->purge($name);
        }
    }

    protected function works(RunnerManager $manager, string $name): bool
    {
        try {
            $result = $manager->runner($name)->run(RunnersCommand::PROGRAM, new EmptyBridge, $manager->settings()->limits, Inputs::now());

            return $result->ok && $result->json === '1';
        } catch (Throwable) {
            return false;
        } finally {
            $manager->purge($name);
        }
    }

    /** @return array<string, mixed> */
    protected function block(RunnerManager $manager, string $name): array
    {
        try {
            return $manager->settings()->block($name);
        } catch (RunnerUnavailable|InvalidConfig) {
            return [];
        }
    }

    /** @return list<string> */
    protected function scriptArgs(): array
    {
        $args = $this->argument('args');

        return is_array($args) ? array_values(array_map('strval', $args)) : [];
    }

    protected function envFile(): EnvFile
    {
        return new EnvFile($this->laravel->environmentFilePath());
    }

    /**
     * Writes env lines and prints one line for each. Never prints a token.
     *
     * @param  array<string, string>  $values
     */
    protected function writeEnv(array $values, ?EnvFile $env = null): void
    {
        $env ??= $this->envFile();

        if (! $env->exists()) {
            $this->noEnvFile($env, array_map(fn (string $k, string $v): string => "{$k}={$v}", array_keys($values), $values));

            return;
        }

        $changed = $env->set($values);
        $this->envChanged = $this->envChanged || $changed !== [];

        // One blank line before the env lines, also after the output of a script.
        if ($this->output->newLinesWritten() < 2) {
            $this->newLine();
        }

        foreach ($values as $name => $value) {
            if ($name === self::WORKERD_TOKEN_ENV) {
                continue;
            }
            // A plain line: a console component would cut the base path out of a socket path.
            $this->line("  {$name}={$value} (".(in_array($name, $changed, true) ? 'written to '.basename($env->path) : 'already set').')');
        }
    }

    /** @param  list<string>  $lines */
    protected function noEnvFile(EnvFile $env, array $lines): void
    {
        $this->components->warn("No env file at {$env->path}. Nothing was written. Set these env values:");

        foreach ($lines as $line) {
            $this->line("    {$line}");
        }
    }

    protected function next(string $command): void
    {
        if (($this->envChanged || $this->configStale) && $this->laravel->configurationIsCached()) {
            $this->components->warn('The config is cached. Run php artisan config:cache, so that the app reads the new env lines.');
        }

        $this->components->info("Next step: {$command}");
    }
}
