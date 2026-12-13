<?php

declare(strict_types=1);

// CodeMode\Laravel\Setup\Foreground with real processes: a PHP child calls
// run(), as codemode:start does.

/**
 * Starts a PHP child that prints its pid and then calls Foreground::run().
 *
 * @param  list<string>  $command
 * @param  array<string, string>  $env
 * @return array{process: resource, pipes: array<int, resource>, pid: int}
 */
function foregroundChild(bool $replace, array $command, array $env = []): array
{
    $autoload = dirname(__DIR__, 2).'/vendor/autoload.php';
    $code = 'require '.var_export($autoload, true).'; echo getmypid(), "\n"; '
        .'exit((new CodeMode\Laravel\Setup\Foreground(replace: '.($replace ? 'true' : 'false').'))->run('
        .var_export($command, true).', '.var_export($env, true).'));';
    $process = proc_open([PHP_BINARY, '-r', $code], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $pid = (int) trim((string) fgets($pipes[1]));

    return ['process' => $process, 'pipes' => $pipes, 'pid' => $pid];
}

/**
 * The rest of the output and the exit status of a child.
 *
 * @param  array{process: resource, pipes: array<int, resource>, pid: int}  $child
 * @return array{string, int}
 */
function finishChild(array $child): array
{
    $out = (string) stream_get_contents($child['pipes'][1]);
    stream_get_contents($child['pipes'][2]);
    fclose($child['pipes'][1]);
    fclose($child['pipes'][2]);
    $status = proc_close($child['process']);

    return [$out, $status];
}

/** The pids below $pid (Linux). */
function descendants(int $pid): array
{
    $found = [];
    $queue = [$pid];
    while ($queue !== []) {
        $p = array_shift($queue);
        $children = trim((string) @file_get_contents("/proc/{$p}/task/{$p}/children"));
        foreach ($children === '' ? [] : explode(' ', $children) as $child) {
            $found[] = (int) $child;
            $queue[] = (int) $child;
        }
    }

    return $found;
}

/** The pid of the first process below $pid whose command line contains $text, waiting up to 5 s. */
function waitForDescendant(int $pid, string $text): ?int
{
    $until = microtime(true) + 5;
    while (microtime(true) < $until) {
        foreach (descendants($pid) as $child) {
            if (str_contains(str_replace("\0", ' ', (string) @file_get_contents("/proc/{$child}/cmdline")), $text)) {
                return $child;
            }
        }
        usleep(20_000);
    }

    return null;
}

/** True when the process is gone (or a zombie), waiting up to 5 s. */
function waitGone(int $pid): bool
{
    $until = microtime(true) + 5;
    while (microtime(true) < $until) {
        $stat = @file_get_contents("/proc/{$pid}/stat");
        if ($stat === false || preg_match('/^\d+ \(.*\) Z /', $stat) === 1) {
            return true;
        }
        usleep(20_000);
    }

    return false;
}

it('replaces the process: the command keeps the pid and gives its exit status', function () {
    $child = foregroundChild(true, [PHP_BINARY, '-r', 'echo getmypid(), " ", getenv("A"), "\n"; exit(7);'], ['A' => 'b']);
    [$out, $status] = finishChild($child);

    expect(trim($out))->toBe("{$child['pid']} b")
        ->and($status)->toBe(7);
})->skip(! function_exists('pcntl_exec'), 'needs ext-pcntl');

it('runs the command as a child when it does not replace the process, with the given environment and exit status', function () {
    $child = foregroundChild(false, [PHP_BINARY, '-r', 'echo getenv("A"), " ", getenv("HOME") === false ? "no-home" : "home", "\n"; exit(5);'], ['A' => 'c']);
    [$out, $status] = finishChild($child);

    expect(trim($out))->toBe('c no-home')
        ->and($status)->toBe(5);
});

it('stops the child when the PHP process gets kill -9 (child mode)', function () {
    $child = foregroundChild(false, ['sleep', '30']);
    $sleep = waitForDescendant($child['pid'], 'sleep 30');
    expect($sleep)->not->toBeNull();

    posix_kill($child['pid'], SIGKILL);
    finishChild($child);

    expect(waitGone((int) $sleep))->toBeTrue();
})->skip(! is_dir('/proc') || ! function_exists('posix_kill'), 'needs Linux /proc and ext-posix');

it('keeps the order of the lines in a stdout file in child mode', function () {
    $dir = setupBase().'/fg'.bin2hex(random_bytes(3));
    mkdir($dir, 0700);
    $file = "{$dir}/out.log";
    $autoload = dirname(__DIR__, 2).'/vendor/autoload.php';
    // As codemode:start: the command writes through php://stdout, then the child writes.
    $code = 'require '.var_export($autoload, true).'; $o = fopen("php://stdout", "w"); fwrite($o, "first line of the parent\n"); fflush($o); '
        .'exit((new CodeMode\Laravel\Setup\Foreground(replace: false))->run(["/bin/echo", "ready"], []));';
    $process = proc_open([PHP_BINARY, '-r', $code], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $file, 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    $status = proc_close($process);
    $out = (string) file_get_contents($file);
    unlink($file);
    rmdir($dir);

    expect($status)->toBe(0)
        ->and($out)->toBe("first line of the parent\nready\n");
});
