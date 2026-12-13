<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Setup;

use RuntimeException;

/**
 * Runs the long-lived process of a runner in the foreground, for
 * codemode:start under a process supervisor.
 *
 * With ext-pcntl, the command replaces this PHP process (pcntl_exec): it
 * keeps the pid, so the supervisor's SIGTERM, SIGINT and SIGKILL reach the
 * command itself, and its exit status is the status of codemode:start. A
 * child of PHP would live on after a SIGKILL of PHP.
 *
 * Without ext-pcntl, the command runs as a child below a small shell. The
 * shell holds the read end of a pipe from PHP. When PHP dies for any reason,
 * also on SIGKILL, the pipe closes and the shell sends SIGTERM to the command.
 */
class Foreground
{
    /**
     * The watch: $@ is the command. When fd 4 (the pipe from PHP) closes,
     * the watch sends SIGTERM to the command. The shell exits with the
     * status of the command.
     */
    private const WATCH = <<<'SH'
        exec 4<&0
        "$@" </dev/null 4<&- &
        c=$!
        ( read -r _ <&4; kill -TERM "$c" 2>/dev/null ) &
        r=$!
        exec 4<&-
        wait "$c"; s=$?
        kill "$r" 2>/dev/null
        exit "$s"
        SH;

    private bool $replace;

    /**
     * @param  bool|null  $replace  replace this process; null: when ext-pcntl has pcntl_exec
     */
    public function __construct(?bool $replace = null)
    {
        $this->replace = $replace ?? function_exists('pcntl_exec');
    }

    /**
     * Runs the command with exactly this environment. When it replaces this
     * process, it does not return.
     *
     * @param  list<string>  $command  an absolute path, then the arguments
     * @param  array<string, string>  $env
     * @return int the exit status of the command
     *
     * @throws RuntimeException when the command cannot start
     */
    public function run(array $command, array $env): int
    {
        if ($this->replace) {
            @fflush(STDOUT);
            @fflush(STDERR);
            pcntl_exec($command[0], array_slice($command, 1), $env);

            throw new RuntimeException("Cannot run {$command[0]}: ".pcntl_strerror(pcntl_get_last_error()).'.');
        }

        // Only fd 0 is given. The child gets fd 1 and fd 2 of this process as
        // they are: STDOUT as a stream would first move the offset of a file
        // to where PHP thinks it is, and the child would write over earlier lines.
        $process = proc_open(
            ['/bin/sh', '-c', self::WATCH, 'codemode-start', ...$command],
            [0 => ['pipe', 'r']],
            $pipes,
            null,
            $env,
        );
        if (! is_resource($process)) {
            throw new RuntimeException("Cannot run {$command[0]}.");
        }

        // Keep $pipes[0] open: its end is the signal to the watch.
        $status = proc_get_status($process);
        while ($status['running']) {
            usleep(50_000);
            $status = proc_get_status($process);
        }
        fclose($pipes[0]);
        proc_close($process);

        return $status['exitcode'];
    }
}
