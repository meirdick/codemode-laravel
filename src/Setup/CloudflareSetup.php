<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Setup;

use CodeMode\RunnerFault;
use Illuminate\Support\Env;

/**
 * The deploy commands that the Laravel commands give for the Cloudflare
 * runner. Each command names the Worker and the env file, so that it is
 * safe to follow word for word: the bare deploy script can deploy or rotate
 * the token of another Worker. The account ID is never in a command: the
 * user sets CLOUDFLARE_ACCOUNT_ID.
 */
final class CloudflareSetup
{
    /** The deploy script of codemode/runner-cloudflare. */
    public const SCRIPT = 'codemode-cloudflare-deploy';

    /** The env name of the Worker name, that the deploy script writes. */
    public const WORKER_ENV = 'CODEMODE_CLOUDFLARE_WORKER';

    public const URL_ENV = 'CODEMODE_CLOUDFLARE_URL';

    public const TOKEN_ENV = 'CODEMODE_CLOUDFLARE_TOKEN';

    /** A name that the deploy script refuses (it must start with codemode-). */
    public const NAME_PLACEHOLDER = 'NAME';

    /** The default Worker name of the deploy script. */
    public const DEFAULT_NAME = 'codemode-runner';

    /** The default daily cap (MAX_DYNAMIC_WORKERS_PER_DAY in worker/wrangler.jsonc). */
    public const DEFAULT_DAILY_CAP = 1000;

    /** A Worker name that the deploy script takes. */
    public const WORKER_NAME = '/^codemode-[a-z0-9]([a-z0-9-]*[a-z0-9])?$/';

    /** The start of the text of a start that the daily cap refused (StartFault::DAILY_CAP_TEXT of codemode/runner-workerd). */
    public const DAILY_CAP_TEXT = 'The daily cap of ';

    /** The memory cap of an isolate on Cloudflare (CloudflareRunner::MEMORY_CAP_BYTES). */
    public const MEMORY_CAP_BYTES = 134_217_728;

    /** The env name of limits.max_memory_bytes. */
    public const MEMORY_ENV = 'CODEMODE_MAX_MEMORY_BYTES';

    private function __construct() {}

    /**
     * The Worker name of a workers.dev URL (https://<name>.<subdomain>.workers.dev),
     * as CloudflareRunner::workerName() reads it. Null for another URL, and
     * for a name that does not start with codemode-.
     */
    public static function workerName(mixed $url): ?string
    {
        $host = is_string($url) ? parse_url($url, PHP_URL_HOST) : null;

        if (! is_string($host) || ! str_ends_with(strtolower($host), '.workers.dev')) {
            return null;
        }

        $label = strtolower(explode('.', $host)[0]);

        return preg_match('/^codemode-[a-z0-9-]+$/', $label) === 1 ? $label : null;
    }

    /**
     * The Worker name to put in a command: the name of the URL, else the
     * CODEMODE_CLOUDFLARE_WORKER line of the env file, else that env value
     * from outside the file. Null when none is a valid name.
     */
    public static function storedName(mixed $url, string $envFile): ?string
    {
        $name = self::workerName($url);

        if ($name !== null) {
            return $name;
        }

        $env = new EnvFile($envFile);

        foreach ([$env->exists() ? $env->get(self::WORKER_ENV) : null, Env::get(self::WORKER_ENV)] as $value) {
            if (is_string($value) && strlen($value) <= 63 && preg_match(self::WORKER_NAME, $value) === 1) {
                return $value;
            }
        }

        return null;
    }

    /**
     * The deploy command, with --name and --env-file.
     *
     * @param  list<string>  $options  more options, before --name
     */
    public static function command(?string $name, string $envFile, array $options = []): string
    {
        return implode(' ', ['vendor/bin/'.self::SCRIPT, ...$options, '--name', $name ?? self::NAME_PLACEHOLDER, '--env-file', self::quote($envFile)]);
    }

    /** The line before a deploy command. */
    public static function accountLine(?string $name): string
    {
        return 'Set CLOUDFLARE_ACCOUNT_ID first (wrangler whoami lists the account IDs)'
            .($name === null ? ', and put the name of the Worker (it starts with codemode-) for '.self::NAME_PLACEHOLDER : '').'. Then run:';
    }

    /**
     * The text of a fault of a Worker with no RUNNER_TOKEN secret (HTTP 503),
     * as WorkerdRunner gives it.
     */
    public const NO_TOKEN_TEXT = 'no RUNNER_TOKEN';

    /**
     * The setup lines for a Worker with no RUNNER_TOKEN secret: a deploy that
     * makes a new token. A deploy with --keep-token does not set one.
     *
     * @return list<string>
     */
    public static function noTokenLines(?string $name, string $envFile): array
    {
        return [
            'setup: the Worker has no token. Deploy it with a new token (each app server then needs the new '.self::TOKEN_ENV.' line). '.self::accountLine($name),
            '       '.self::command($name, $envFile),
        ];
    }

    /**
     * The setup lines of codemode:runners for a fault of the cloudflare runner.
     * A deploy command comes only for a fault that a deploy fixes: a loader
     * of another version (or a Worker with other code), the daily cap, a
     * Worker with no token, and a refused token. A memory setting above the
     * cap, a block that is not valid and a refusal of the platform name
     * their own fix.
     *
     * @param  array<string, mixed>  $block
     * @param  string  $cause  the text of the fault
     * @return list<string>
     */
    public static function faultLines(RunnerFault $reason, array $block, string $envFile, string $cause = ''): array
    {
        $name = self::storedName($block['url'] ?? null, $envFile);

        if ($reason === RunnerFault::Misconfigured && str_contains($cause, self::NO_TOKEN_TEXT)) {
            return self::noTokenLines($name, $envFile);
        }

        if ($reason === RunnerFault::Misconfigured && str_contains($cause, 'max_memory_bytes')) {
            return ['setup: set limits.max_memory_bytes ('.self::MEMORY_ENV.') to '.self::MEMORY_CAP_BYTES.' or less: an isolate on Cloudflare has at most 128 MB. A deploy does not change this cap.'];
        }

        if ($reason === RunnerFault::Misconfigured && str_contains($cause, 'cannot be built')) {
            return ['setup: correct the cloudflare block of config/codemode.php ('.self::URL_ENV.', '.self::TOKEN_ENV.'). The cause names the key. The URL and the token are the lines that the deploy wrote to the env file.'];
        }

        if ($reason === RunnerFault::Capacity && ! str_contains($cause, self::DAILY_CAP_TEXT)) {
            return ['setup: Cloudflare refused to start a Dynamic Worker. This is a limit of the platform, not the daily cap of the Worker, and a deploy does not change it. Try again later. If it stays, check the limits of the account and its Workers Paid plan.'];
        }

        return match ($reason) {
            RunnerFault::Auth => [
                'setup: the Worker refused the token. Give this app the '.self::TOKEN_ENV.' line of the token of the app server that deployed the Worker last.',
                '       Or make a new token (each app server then needs the new line). '.self::accountLine($name),
                '       '.self::command($name, $envFile),
            ],
            RunnerFault::Misconfigured => [
                'setup: the Worker runs another loader version or other code. To deploy the loader of this version again and keep its token: '.self::accountLine($name),
                '       '.self::command($name, $envFile, ['--keep-token']),
            ],
            RunnerFault::Capacity => [
                'setup: at the daily cap, every run is refused until 00:00 UTC. To raise the cap, put a number for N. '.self::accountLine($name),
                '       '.self::command($name, $envFile, ['--keep-token', '--daily-cap', 'N']),
            ],
            default => [],
        };
    }

    /** A path for a shell line: quoted only when it needs it. */
    public static function quote(string $path): string
    {
        return preg_match('/^[A-Za-z0-9_\/.,:@%+=-]+$/', $path) === 1 ? $path : escapeshellarg($path);
    }
}
