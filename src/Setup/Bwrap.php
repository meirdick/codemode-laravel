<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Setup;

use Illuminate\Support\Facades\Process;
use RuntimeException;
use Throwable;

/**
 * The bwrap setting of the workerd sidecar, for codemode:install and
 * codemode:start. bwrap is on when it can run: the setup script of the
 * workerd package checks it (`--check --bwrap`). bwrap needs a unix socket
 * URL, because in bwrap workerd has no network.
 */
final class Bwrap
{
    /** The env name of the setting of the workerd block. */
    public const ENV = 'CODEMODE_WORKERD_BWRAP';

    /** The longest run of the check, in seconds. */
    public const CHECK_TIMEOUT_S = 60;

    /** The start of the line of the setup script when bwrap cannot run workerd. */
    public const SCRIPT_REASON = 'codemode-workerd: bwrap cannot run workerd on this host: ';

    private function __construct() {}

    /**
     * Can bwrap run workerd on this host? Runs the setup script of the
     * workerd package with `--check --bwrap`.
     *
     * @return string|null null when it can; else the reason, in one line
     *
     * @throws RuntimeException when workerd itself does not run (missing,
     *                          too old): that is not a reason to turn bwrap off
     */
    public static function check(Scripts $scripts, string $script, string $basePath): ?string
    {
        try {
            $result = Process::path($basePath)
                ->timeout(self::CHECK_TIMEOUT_S)
                ->run($scripts->command($script, ['--check', '--bwrap']));
        } catch (Throwable $e) {
            return 'bwrap cannot run workerd on this host (the check did not run: '.rtrim($e->getMessage(), '.').')';
        }

        if ($result->successful()) {
            return null;
        }

        $line = trim(explode("\n", trim($result->errorOutput() ?: $result->output()))[0]);

        if (! str_starts_with($line, self::SCRIPT_REASON)) {
            // The script stopped before the bwrap step: workerd is missing or
            // too old, or the script failed. bwrap stays as it is set.
            $text = rtrim(trim((string) preg_replace('/^codemode-workerd: /', '', $line)), '.');

            throw new RuntimeException('The bwrap check did not run, because workerd does not run: '
                .($text !== '' ? $text : "vendor/bin/{$script} --check --bwrap exited with status {$result->exitCode()}")
                .'. This is a fault of workerd, not of bwrap, so the bwrap setting does not change.');
        }

        $reason = rtrim(trim(substr($line, strlen(self::SCRIPT_REASON))), '.');

        return 'bwrap cannot run workerd on this host ('.($reason !== '' ? $reason : 'no reason given').')';
    }

    /**
     * Why bwrap cannot use this socket, or null when it can. workerd in
     * bwrap sees the directory of the socket, so the sidecar refuses a
     * socket directly in /tmp or in the temp dir of the system.
     */
    public static function socketReason(string $urlEnv, string $socket): ?string
    {
        $dir = dirname($socket);

        return $dir === '/tmp' || $dir === sys_get_temp_dir()
            ? "the socket of {$urlEnv} is directly in {$dir}, and bwrap needs the socket in a directory of its own"
            : null;
    }

    /**
     * The reason when the URL is TCP. $outside: the value is set outside the
     * env file (a process env var), so a line of the env file does not win.
     */
    public static function tcpReason(string $urlEnv, string $url, bool $outside = false): string
    {
        return $outside
            ? "{$urlEnv} is set outside the env file to a TCP URL ({$url}), and bwrap needs a unix socket"
            : "{$urlEnv} is a TCP URL ({$url}), and bwrap needs a unix socket";
    }

    /** Does `codemode:install workerd --socket` remove this reason? */
    public static function socketFixes(string $urlEnv, string $reason): bool
    {
        return str_starts_with($reason, "{$urlEnv} is a TCP URL")
            || str_starts_with($reason, "the socket of {$urlEnv} is directly in");
    }
}
