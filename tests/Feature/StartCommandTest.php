<?php

declare(strict_types=1);

use CodeMode\Laravel\Console\StartCommand;
use CodeMode\Laravel\Tests\Fixtures\NoTerminalStartCommand;
use CodeMode\Laravel\Tests\Fixtures\ThirdPartyFactory;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;

/** A free TCP port on 127.0.0.1 that nothing serves. */
function freeTcpPort(): int
{
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $name = (string) stream_socket_get_name($server, false);
    fclose($server);

    return (int) substr($name, strrpos($name, ':') + 1);
}

/** A workerd block on a free TCP port with a token. */
function workerdOnTcp(): string
{
    $url = 'http://127.0.0.1:'.freeTcpPort();
    config()->set('codemode.default', 'workerd');
    config()->set('codemode.runners.workerd.url', $url);
    config()->set('codemode.runners.workerd.token', str_repeat('c', 64));

    return $url;
}

/** The fake answer of vendor/bin/codemode-workerd --check --bwrap. */
function fakeBwrapCheck(bool $ok = true, string $reason = 'bwrap: No permissions to create new namespace'): void
{
    Process::fake(['*codemode-workerd*--check*--bwrap*' => $ok
        ? Process::result("workerd 2026-12-09 at /cache/workerd: ok in bwrap\n")
        : Process::result(errorOutput: "codemode-workerd: bwrap cannot run workerd on this host: {$reason}.\n", exitCode: 2)]);
}

/** A workerd block on a unix socket under the app, with a token. */
function workerdOnSocket(string $dir, mixed $bwrap = null): string
{
    $url = "unix://{$dir}/run/w.sock";
    config()->set('codemode.default', 'workerd');
    config()->set('codemode.runners.workerd.url', $url);
    config()->set('codemode.runners.workerd.token', str_repeat('c', 64));
    config()->set('codemode.runners.workerd.bwrap', $bwrap);

    return $url;
}

function bwrapChecked(): bool
{
    try {
        Process::assertRan(fn (PendingProcess $p) => is_array($p->command) && array_slice($p->command, -2) === ['--check', '--bwrap']);

        return true;
    } catch (PHPUnit\Framework\AssertionFailedError) {
        return false;
    }
}

// No real child process in this file. By default bwrap can run.
beforeEach(function () {
    Process::preventStrayProcesses();
    fakeBwrapCheck();
});

afterEach(function () {
    removeSetupApps();
    removeOutsideEnv();
});

it('prints one line and exits 0 for a runner with no long-lived process', function () {
    withDrivers(['interpreter', 'workerd']);
    $foreground = fakeForeground();
    setupApp();

    $this->artisan('codemode:start')
        ->expectsOutputToContain('The interpreter runner has no long-lived process. Nothing to start.')
        ->assertExitCode(0);

    expect($foreground->calls)->toBe(0);
});

it('starts the sidecar of the default runner with the URL of the config, and the token in the environment only', function () {
    withDrivers(['interpreter', 'workerd']);
    $foreground = fakeForeground();
    $dir = setupApp();
    $url = workerdOnTcp();

    $this->artisan('codemode:start')
        ->expectsOutputToContain("Starting the workerd sidecar at {$url}.")
        ->assertExitCode(0);

    expect($foreground->calls)->toBe(1)
        ->and($foreground->command)->toBe([PHP_BINARY, "{$dir}/vendor/bin/codemode-workerd", "--url={$url}", '--timeout-ms=10000'])
        ->and($foreground->env['CODEMODE_WORKERD_TOKEN'])->toBe(str_repeat('c', 64))
        ->and(implode(' ', $foreground->command))->not->toContain(str_repeat('c', 64));
});

it('gives the sidecar the exit status of the sidecar', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeForeground(2);
    setupApp();
    workerdOnTcp();

    $this->artisan('codemode:start')->assertExitCode(2);
});

it('sets --timeout-ms from codemode.limits.timeout_ms', function () {
    withDrivers(['interpreter', 'workerd']);
    $foreground = fakeForeground();
    setupApp();
    workerdOnTcp();
    config()->set('codemode.limits.timeout_ms', 25000);

    $this->artisan('codemode:start')->assertExitCode(0);

    expect($foreground->command)->toContain('--timeout-ms=25000');
});

it('passes --heap-mb, --max-rss-mb and --bwrap through', function () {
    withDrivers(['interpreter', 'workerd']);
    $foreground = fakeForeground();
    $dir = setupApp();
    config()->set('codemode.default', 'workerd');
    config()->set('codemode.runners.workerd.url', "unix://{$dir}/run/w.sock");
    config()->set('codemode.runners.workerd.token', str_repeat('c', 64));

    $this->artisan('codemode:start --bwrap --heap-mb=256 --max-rss-mb=512')
        ->expectsOutputToContain('bwrap is on (--bwrap).')
        ->assertExitCode(0);

    expect(array_slice($foreground->command, 2))->toBe(["--url=unix://{$dir}/run/w.sock", '--timeout-ms=10000', '--heap-mb=256', '--max-rss-mb=512', '--bwrap']);
});

// bwrap (R6 of the bwrap default, 2026-12-13)

it('with the setting on, starts workerd in bwrap after the check', function () {
    withDrivers(['interpreter', 'workerd']);
    $foreground = fakeForeground();
    $dir = setupApp();
    workerdOnSocket($dir, true);

    $this->artisan('codemode:start --no-interaction')
        ->expectsOutputToContain('bwrap is on (CODEMODE_WORKERD_BWRAP=true).')
        ->assertExitCode(0);

    expect(bwrapChecked())->toBeTrue()
        ->and($foreground->command)->toContain('--bwrap');
});

it('with the setting on, fails with the reason when bwrap cannot run now, also at a terminal', function (string $flags) {
    withDrivers(['interpreter', 'workerd']);
    fakeBwrapCheck(false);
    $foreground = fakeForeground();
    $dir = setupApp();
    workerdOnSocket($dir, true);

    $this->artisan("codemode:start {$flags}")
        ->expectsOutputToContain('bwrap is on (CODEMODE_WORKERD_BWRAP=true), but bwrap cannot run workerd on this host (bwrap: No permissions to create new namespace).')
        ->expectsOutputToContain('codemode:start does not start workerd without bwrap.')
        ->assertExitCode(1);

    expect($foreground->calls)->toBe(0);
})->with(['a terminal' => '', 'no interaction' => '--no-interaction']);

it('with the setting on, refuses a TCP URL', function () {
    withDrivers(['interpreter', 'workerd']);
    $foreground = fakeForeground();
    $dir = setupApp();
    workerdOnTcp();
    config()->set('codemode.runners.workerd.bwrap', true);

    $this->artisan('codemode:start')
        ->expectsOutputToContain('bwrap is on (CODEMODE_WORKERD_BWRAP=true), and bwrap needs a unix socket: in bwrap, workerd has no network.')
        ->assertExitCode(1);

    expect($foreground->calls)->toBe(0);
});

it('with the setting off, starts without bwrap and without a check, and says so in one line', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeBwrapCheck(false);
    $foreground = fakeForeground();
    $dir = setupApp();
    workerdOnSocket($dir, false);

    $this->artisan('codemode:start --no-interaction')
        ->expectsOutputToContain('bwrap is off (CODEMODE_WORKERD_BWRAP=false): workerd runs with no outer sandbox.')
        ->assertExitCode(0);

    expect(bwrapChecked())->toBeFalse()
        ->and($foreground->command)->not->toContain('--bwrap');
});

it('with no setting, turns bwrap on when it can run', function () {
    withDrivers(['interpreter', 'workerd']);
    $foreground = fakeForeground();
    $dir = setupApp();
    workerdOnSocket($dir);

    $this->artisan('codemode:start --no-interaction')
        ->expectsOutputToContain('bwrap is on (CODEMODE_WORKERD_BWRAP is not set, and bwrap can run here).')
        ->assertExitCode(0);

    expect($foreground->command)->toContain('--bwrap');
});

it('with no setting, at a terminal, reports and starts without bwrap when it cannot run', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeBwrapCheck(false);
    $foreground = fakeForeground();
    $dir = setupApp();
    workerdOnSocket($dir);

    $this->artisan('codemode:start')
        ->expectsOutputToContain('bwrap is off: bwrap cannot run workerd on this host (bwrap: No permissions to create new namespace). workerd runs with no outer sandbox.')
        ->assertExitCode(0);

    expect($foreground->calls)->toBe(1)
        ->and($foreground->command)->not->toContain('--bwrap');
});

it('with no setting and --no-interaction, fails when bwrap cannot run, and names --no-bwrap', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeBwrapCheck(false);
    $foreground = fakeForeground();
    $dir = setupApp();
    workerdOnSocket($dir);

    $this->artisan('codemode:start --no-interaction')
        ->expectsOutputToContain('bwrap cannot be on: bwrap cannot run workerd on this host (bwrap: No permissions to create new namespace).')
        ->expectsOutputToContain('Start with --no-bwrap, or set CODEMODE_WORKERD_BWRAP=false')
        ->assertExitCode(1);

    expect($foreground->calls)->toBe(0);
});

it('with no setting and no terminal, fails when bwrap cannot run, also without --no-interaction', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeBwrapCheck(false);
    $foreground = fakeForeground();
    $dir = setupApp();
    workerdOnSocket($dir);
    app()->bind(StartCommand::class, NoTerminalStartCommand::class);

    $this->artisan('codemode:start')
        ->expectsOutputToContain('--no-bwrap')
        ->assertExitCode(1);

    expect($foreground->calls)->toBe(0);
});

it('with no setting and no terminal, fails on a TCP URL without a check', function () {
    withDrivers(['interpreter', 'workerd']);
    $foreground = fakeForeground();
    setupApp();
    $url = workerdOnTcp();

    $this->artisan('codemode:start --no-interaction')
        ->expectsOutputToContain("bwrap cannot be on: CODEMODE_WORKERD_URL is a TCP URL ({$url}), and bwrap needs a unix socket.")
        ->assertExitCode(1);

    expect(bwrapChecked())->toBeFalse()
        ->and($foreground->calls)->toBe(0);
});

it('with no setting, at a terminal, starts without bwrap when the socket is directly in /tmp', function () {
    withDrivers(['interpreter', 'workerd']);
    $foreground = fakeForeground();
    setupApp();
    config()->set('codemode.default', 'workerd');
    config()->set('codemode.runners.workerd.url', 'unix:///tmp/codemode-test-'.bin2hex(random_bytes(4)).'.sock');
    config()->set('codemode.runners.workerd.token', str_repeat('c', 64));

    $this->artisan('codemode:start')
        ->expectsOutputToContain('bwrap needs the socket in a directory of its own')
        ->assertExitCode(0);

    expect(bwrapChecked())->toBeFalse()
        ->and($foreground->command)->not->toContain('--bwrap');
});

it('--no-bwrap overrides the setting on for one start, with no check', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeBwrapCheck(false);
    $foreground = fakeForeground();
    $dir = setupApp();
    workerdOnSocket($dir, true);

    $this->artisan('codemode:start --no-bwrap --no-interaction')
        ->expectsOutputToContain('bwrap is off (--no-bwrap): workerd runs with no outer sandbox.')
        ->assertExitCode(0);

    expect(bwrapChecked())->toBeFalse()
        ->and($foreground->command)->not->toContain('--bwrap');
});

it('--no-bwrap starts on a TCP URL with no setting and no terminal', function () {
    withDrivers(['interpreter', 'workerd']);
    $foreground = fakeForeground();
    setupApp();
    workerdOnTcp();

    $this->artisan('codemode:start --no-bwrap --no-interaction')->assertExitCode(0);

    expect($foreground->calls)->toBe(1);
});

it('--bwrap overrides the setting off for one start, after the check', function () {
    withDrivers(['interpreter', 'workerd']);
    $foreground = fakeForeground();
    $dir = setupApp();
    workerdOnSocket($dir, false);

    $this->artisan('codemode:start --bwrap --no-interaction')
        ->expectsOutputToContain('bwrap is on (--bwrap).')
        ->assertExitCode(0);

    expect(bwrapChecked())->toBeTrue()
        ->and($foreground->command)->toContain('--bwrap');
});

it('refuses --bwrap together with --no-bwrap', function () {
    withDrivers(['interpreter', 'workerd']);
    $foreground = fakeForeground();
    $dir = setupApp();
    workerdOnSocket($dir);

    $this->artisan('codemode:start --bwrap --no-bwrap')
        ->expectsOutputToContain('Give --bwrap or --no-bwrap, not both.')
        ->assertExitCode(2);

    expect($foreground->calls)->toBe(0);
});

it('reads the bwrap settings 1, "1" and "true" as on (rule 14.6)', function (mixed $setting) {
    withDrivers(['interpreter', 'workerd']);
    $foreground = fakeForeground();
    $dir = setupApp();
    workerdOnSocket($dir, $setting);

    $this->artisan('codemode:start --no-interaction')
        ->expectsOutputToContain('bwrap is on (CODEMODE_WORKERD_BWRAP=true).')
        ->assertExitCode(0);

    expect(bwrapChecked())->toBeTrue()
        ->and($foreground->command)->toContain('--bwrap');
})->with(['1' => 1, '"1"' => '1', '"true"' => 'true']);

it('reads the bwrap settings 0, "0" and "false" as off (rule 14.6)', function (mixed $setting) {
    withDrivers(['interpreter', 'workerd']);
    fakeBwrapCheck(false);
    $foreground = fakeForeground();
    $dir = setupApp();
    workerdOnSocket($dir, $setting);

    $this->artisan('codemode:start --no-interaction')
        ->expectsOutputToContain('bwrap is off (CODEMODE_WORKERD_BWRAP=false): workerd runs with no outer sandbox.')
        ->assertExitCode(0);

    expect(bwrapChecked())->toBeFalse()
        ->and($foreground->command)->not->toContain('--bwrap');
})->with(['0' => 0, '"0"' => '0', '"false"' => 'false']);

it('refuses a bwrap setting that is not true or false', function (mixed $setting) {
    withDrivers(['interpreter', 'workerd']);
    $foreground = fakeForeground();
    $dir = setupApp();
    workerdOnSocket($dir, $setting);

    $this->artisan('codemode:start')
        ->expectsOutputToContain('CODEMODE_WORKERD_BWRAP must be true or false. It is '.var_export($setting, true).'.')
        ->assertExitCode(1);

    expect($foreground->calls)->toBe(0);
})->with(['yes' => 'yes', 'on' => 'on', '2' => 2]);

it('runs no bwrap check for a runner with no long-lived process', function () {
    withDrivers(['interpreter', 'workerd', 'cloudflare']);
    $foreground = fakeForeground();
    setupApp();
    config()->set('codemode.default', 'cloudflare');

    $this->artisan('codemode:start --no-interaction')
        ->expectsOutputToContain('The cloudflare runner has no long-lived process. Nothing to start.')
        ->assertExitCode(0);

    expect(bwrapChecked())->toBeFalse()
        ->and($foreground->calls)->toBe(0);
});

it('refuses --bwrap on a TCP URL, and names the env line with a socket under storage', function () {
    withDrivers(['interpreter', 'workerd']);
    $foreground = fakeForeground();
    $dir = setupApp();
    workerdOnTcp();

    $this->artisan('codemode:start --bwrap')
        ->expectsOutputToContain("CODEMODE_WORKERD_URL=unix://{$dir}/storage/codemode/workerd.sock")
        ->assertExitCode(1);

    expect($foreground->calls)->toBe(0);
});

it('refuses a TCP URL with no token', function () {
    withDrivers(['interpreter', 'workerd']);
    $foreground = fakeForeground();
    setupApp();
    workerdOnTcp();
    config()->set('codemode.runners.workerd.token', null);

    $this->artisan('codemode:start')
        ->expectsOutputToContain('The workerd runner has no token. Run php artisan codemode:install workerd, or set CODEMODE_WORKERD_TOKEN.')
        ->assertExitCode(1);

    expect($foreground->calls)->toBe(0);
});

it('passes --no-token for a unix socket with no token, and makes the socket directory for this user only', function () {
    withDrivers(['interpreter', 'workerd']);
    $foreground = fakeForeground();
    $dir = setupApp();
    config()->set('codemode.default', 'workerd');
    config()->set('codemode.runners.workerd.url', "unix://{$dir}/storage/codemode/workerd.sock");

    $this->artisan('codemode:start')->assertExitCode(0);

    expect($foreground->command)->toContain('--no-token')
        ->and($foreground->env)->not->toHaveKey('CODEMODE_WORKERD_TOKEN')
        ->and(is_dir("{$dir}/storage/codemode"))->toBeTrue()
        ->and(fileperms("{$dir}/storage/codemode") & 0777)->toBe(0700);
});

it('refuses with one line when the URL is already served', function () {
    withDrivers(['interpreter', 'workerd']);
    $foreground = fakeForeground();
    setupApp();
    $url = workerdOnTcp();
    $server = stream_socket_server('tcp://'.substr($url, strlen('http://')));

    try {
        $this->artisan('codemode:start')
            ->expectsOutputToContain("Something already listens on {$url}.")
            ->assertExitCode(1);
    } finally {
        fclose($server);
    }

    expect($foreground->calls)->toBe(0);
});

it('refuses when a unix socket is already served', function () {
    withDrivers(['interpreter', 'workerd']);
    $foreground = fakeForeground();
    $dir = setupApp();
    mkdir("{$dir}/run", 0700);
    $server = stream_socket_server("unix://{$dir}/run/w.sock");
    config()->set('codemode.default', 'workerd');
    config()->set('codemode.runners.workerd.url', "unix://{$dir}/run/w.sock");

    try {
        $this->artisan('codemode:start')
            ->expectsOutputToContain("Something already listens on unix://{$dir}/run/w.sock.")
            ->assertExitCode(1);
    } finally {
        fclose($server);
    }

    expect($foreground->calls)->toBe(0);
});

it('reads the config, not the process environment', function () {
    withDrivers(['interpreter', 'workerd']);
    $foreground = fakeForeground();
    setupApp();
    workerdOnTcp();
    putenv('CODEMODE_WORKERD_TOKEN=from-the-environment-not-the-config');
    putenv('CODEMODE_WORKERD_URL=http://127.0.0.1:9');

    try {
        $this->artisan('codemode:start')->assertExitCode(0);
    } finally {
        putenv('CODEMODE_WORKERD_TOKEN');
        putenv('CODEMODE_WORKERD_URL');
    }

    expect($foreground->env['CODEMODE_WORKERD_TOKEN'])->toBe(str_repeat('c', 64))
        ->and($foreground->env)->not->toHaveKey('CODEMODE_WORKERD_URL');
});

it('starts the block of --runner', function () {
    withDrivers(['interpreter', 'workerd']);
    $foreground = fakeForeground();
    setupApp();
    $port = freeTcpPort();
    config()->set('codemode.runners.fast', ['driver' => 'workerd', 'url' => "http://127.0.0.1:{$port}", 'token' => str_repeat('d', 64)]);

    $this->artisan('codemode:start --runner=fast')->assertExitCode(0);

    expect($foreground->command)->toContain("--url=http://127.0.0.1:{$port}")
        ->and($foreground->env['CODEMODE_WORKERD_TOKEN'])->toBe(str_repeat('d', 64));
});

it('prints the composer line when the workerd package is not installed', function () {
    withDrivers(['interpreter']);
    $foreground = fakeForeground();
    setupApp();
    workerdOnTcp();

    $this->artisan('codemode:start')
        ->expectsOutputToContain('composer require codemode/runner-workerd')
        ->assertExitCode(1);

    expect($foreground->calls)->toBe(0);
});

it('exits 1 for a config that is not valid', function () {
    withDrivers(['interpreter', 'workerd']);
    $foreground = fakeForeground();
    setupApp();
    config()->set('codemode.limits.timeout_ms', 'abc');

    $this->artisan('codemode:start')
        ->expectsOutputToContain('codemode.limits.timeout_ms')
        ->assertExitCode(1);

    expect($foreground->calls)->toBe(0);
});

it('runs the start script that a third-party runner package declares, with its block in the environment', function () {
    withDrivers(['interpreter'], ['acme/codemode-runner-firecracker' => [
        'codemode-runners' => ['firecracker' => ThirdPartyFactory::class],
        'codemode-start' => ['firecracker' => 'firecracker-serve'],
    ]]);
    $foreground = fakeForeground();
    $dir = setupApp(scripts: ['firecracker-serve']);
    config()->set('codemode.default', 'firecracker');
    config()->set('codemode.runners.firecracker', ['driver' => 'firecracker', 'socket' => '/run/fc.sock']);

    $this->artisan('codemode:start')->assertExitCode(0);

    expect($foreground->command)->toBe([PHP_BINARY, "{$dir}/vendor/bin/firecracker-serve"])
        ->and(json_decode($foreground->env['CODEMODE_RUNNER_CONFIG'], true))->toBe(['driver' => 'firecracker', 'socket' => '/run/fc.sock'])
        ->and($foreground->env['CODEMODE_RUNNER_NAME'])->toBe('firecracker');
});

it('exits 1 with the list of runner blocks for a name that has no block and no driver', function () {
    withDrivers(['interpreter', 'workerd']);
    $foreground = fakeForeground();
    setupApp();

    $this->artisan('codemode:start --runner=nosuch')
        ->expectsOutputToContain('There is no runner "nosuch". Runner blocks: ')
        ->assertExitCode(1);

    expect($foreground->calls)->toBe(0);
});

it('exits 1 when the default runner names no block and no driver', function () {
    withDrivers(['interpreter', 'workerd']);
    $foreground = fakeForeground();
    setupApp();
    config()->set('codemode.default', 'workerdd');

    $this->artisan('codemode:start')
        ->expectsOutputToContain('There is no runner "workerdd".')
        ->assertExitCode(1);

    expect($foreground->calls)->toBe(0);
});

it('refuses a URL that the sidecar cannot serve, in one line', function (string $url, string $text) {
    withDrivers(['interpreter', 'workerd']);
    $foreground = fakeForeground();
    setupApp();
    config()->set('codemode.default', 'workerd');
    config()->set('codemode.runners.workerd.url', $url);
    config()->set('codemode.runners.workerd.token', str_repeat('c', 64));

    $this->artisan('codemode:start')
        ->expectsOutputToContain($text)
        ->assertExitCode(1);

    expect($foreground->calls)->toBe(0);
})->with([
    'a path' => ['http://127.0.0.1:38765/foo', 'The URL of the sidecar must be http://<host>:<port> or unix://<absolute path>. It is http://127.0.0.1:38765/foo.'],
    'https' => ['https://127.0.0.1:38765', 'It is https://127.0.0.1:38765.'],
    'an empty socket path' => ['unix://', 'It is unix://.'],
    'a relative socket path' => ['unix://run/w.sock', 'It is unix://run/w.sock.'],
    'no scheme' => ['127.0.0.1:38765', 'It is 127.0.0.1:38765.'],
]);

it('takes a URL with a trailing slash', function () {
    withDrivers(['interpreter', 'workerd']);
    $foreground = fakeForeground();
    setupApp();
    $url = workerdOnTcp();
    config()->set('codemode.runners.workerd.url', "{$url}/");

    $this->artisan('codemode:start')->assertExitCode(0);

    expect($foreground->calls)->toBe(1);
});

it('gives the sidecar no name that the env file of the app sets, but keeps the names it needs and the other names of the host', function () {
    withDrivers(['interpreter', 'workerd']);
    $foreground = fakeForeground();
    setupApp("APP_SECRET_FOR_TEST=x\nWORKERD_BIN=/opt/workerd\n");
    workerdOnTcp();
    // As Laravel does with the values of .env, and as a PHP wrapper script does.
    putenv('APP_SECRET_FOR_TEST=x');
    putenv('WORKERD_BIN=/opt/workerd');
    putenv('STATIC_PHP_PREFIX_FOR_TEST=/opt/php');

    try {
        $this->artisan('codemode:start')->assertExitCode(0);
    } finally {
        putenv('APP_SECRET_FOR_TEST');
        putenv('WORKERD_BIN');
        putenv('STATIC_PHP_PREFIX_FOR_TEST');
    }

    expect($foreground->env)->not->toHaveKey('APP_SECRET_FOR_TEST')
        ->and($foreground->env['WORKERD_BIN'])->toBe('/opt/workerd')
        ->and($foreground->env['STATIC_PHP_PREFIX_FOR_TEST'])->toBe('/opt/php')
        ->and(array_filter(array_keys($foreground->env), fn (string $k) => str_starts_with($k, 'CODEMODE_') && $k !== 'CODEMODE_WORKERD_TOKEN'))->toBe([]);
});

it('refuses when another codemode:start holds the lock of the URL', function () {
    withDrivers(['interpreter', 'workerd']);
    $foreground = fakeForeground();
    $dir = setupApp();
    mkdir("{$dir}/run", 0700);
    config()->set('codemode.default', 'workerd');
    config()->set('codemode.runners.workerd.url', "unix://{$dir}/run/w.sock");
    $lock = fopen("{$dir}/run/w.sock.lock", 'c');
    flock($lock, LOCK_EX);

    try {
        $this->artisan('codemode:start')
            ->expectsOutputToContain('The URL of the sidecar is already served.')
            ->assertExitCode(1);
    } finally {
        fclose($lock);
    }

    expect($foreground->calls)->toBe(0);
});

it('at a terminal, says that bwrap needs a unix socket when the URL is TCP, and starts', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeForeground();
    setupApp();
    $url = workerdOnTcp();

    $this->artisan('codemode:start')
        ->expectsOutputToContain("bwrap is off: CODEMODE_WORKERD_URL is a TCP URL ({$url}), and bwrap needs a unix socket. workerd runs with no outer sandbox. To turn bwrap on, run php artisan codemode:install workerd --socket.")
        ->assertExitCode(0);
});

it('names the real storage path in the --bwrap error, not the path of a link', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeForeground();
    $dir = setupApp();
    mkdir("{$dir}/shared", 0700);
    rmdir("{$dir}/storage");
    symlink("{$dir}/shared", "{$dir}/storage");
    workerdOnTcp();

    $this->artisan('codemode:start --bwrap')
        ->expectsOutputToContain("CODEMODE_WORKERD_URL=unix://{$dir}/shared/codemode/workerd.sock")
        ->assertExitCode(1);
});

// Review findings of the bwrap default (2026-12-13)

it('names the missing bwrap key of an old published config, not an unset env value', function (bool $terminal, int $exit) {
    withDrivers(['interpreter', 'workerd']);
    fakeBwrapCheck(false);
    $foreground = fakeForeground();
    $dir = setupApp("CODEMODE_WORKERD_BWRAP=false\n");
    workerdOnSocket($dir);
    $block = config('codemode.runners.workerd');
    unset($block['bwrap']);
    config()->set('codemode.runners.workerd', $block);

    if (! $terminal) {
        app()->bind(StartCommand::class, NoTerminalStartCommand::class);
    }

    $this->artisan('codemode:start')
        ->expectsOutputToContain("The workerd block of config/codemode.php has no 'bwrap' key, so codemode:start cannot read CODEMODE_WORKERD_BWRAP.")
        ->expectsOutputToContain("Add 'bwrap' => env('CODEMODE_WORKERD_BWRAP'), to the workerd block")
        ->doesntExpectOutputToContain('CODEMODE_WORKERD_BWRAP is not set')
        ->assertExitCode($exit);
})->with(['terminal' => [true, 0], 'no terminal' => [false, 1]]);

it('with no setting and no terminal, names --socket for a TCP URL, and not a plain install', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeForeground();
    setupApp();
    workerdOnTcp();

    $this->artisan('codemode:start --no-interaction')
        ->expectsOutputToContain('php artisan codemode:install workerd --socket')
        ->doesntExpectOutputToContain('Or run php artisan codemode:install workerd.')
        ->assertExitCode(1);
});

it('with no setting and no terminal, names --socket for a socket directly in /tmp', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeForeground();
    setupApp();
    config()->set('codemode.default', 'workerd');
    config()->set('codemode.runners.workerd.url', 'unix:///tmp/codemode-test-'.bin2hex(random_bytes(4)).'.sock');
    config()->set('codemode.runners.workerd.token', str_repeat('c', 64));

    $this->artisan('codemode:start --no-interaction')
        ->expectsOutputToContain('php artisan codemode:install workerd --socket')
        ->assertExitCode(1);
});

it('with no setting and no terminal, does not advise a plain install when bwrap cannot run', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeBwrapCheck(false);
    fakeForeground();
    $dir = setupApp();
    workerdOnSocket($dir);

    $this->artisan('codemode:start --no-interaction')
        ->expectsOutputToContain('Start with --no-bwrap, or set CODEMODE_WORKERD_BWRAP=false')
        ->doesntExpectOutputToContain('Or run php artisan codemode:install workerd.')
        ->assertExitCode(1);
});

it('reports a fault of workerd in the bwrap check as a fault of workerd, and does not advise to turn bwrap off', function (mixed $setting, string $flags) {
    withDrivers(['interpreter', 'workerd']);
    Process::fake(['*codemode-workerd*--check*--bwrap*' => Process::result(errorOutput: "codemode-workerd: workerd was not found in WORKERD_BIN, /home/www/.cache/codemode/workerd or PATH. Run php artisan codemode:install workerd as the user that runs the sidecar.\n", exitCode: 2)]);
    $foreground = fakeForeground();
    $dir = setupApp();
    workerdOnSocket($dir, $setting);

    $this->artisan("codemode:start {$flags}")
        ->expectsOutputToContain('The bwrap check did not run, because workerd does not run: workerd was not found in WORKERD_BIN')
        ->doesntExpectOutputToContain('bwrap cannot run workerd on this host')
        ->doesntExpectOutputToContain('bwrap is off')
        ->doesntExpectOutputToContain('--no-bwrap')
        ->assertExitCode(1);

    expect($foreground->calls)->toBe(0);
})->with([
    'setting on' => [true, '--no-interaction'],
    'not set, terminal' => [null, ''],
    '--bwrap' => [false, '--bwrap'],
]);

it('says that --bwrap and --no-bwrap are for workerd only', function (string $flag) {
    withDrivers(['interpreter', 'cloudflare']);
    fakeForeground();
    setupApp();

    $this->artisan("codemode:start --runner=cloudflare {$flag} --no-interaction")
        ->expectsOutputToContain('--bwrap and --no-bwrap are for workerd only. They do nothing for the cloudflare runner.')
        ->assertExitCode(0);
})->with(['--bwrap', '--no-bwrap']);

it('tests only stdin for a terminal, also in the tests of an app', function () {
    $command = new class extends StartCommand
    {
        public function terminal(): bool
        {
            return $this->hasTerminal();
        }
    };
    $command->setLaravel(app());

    expect(app()->runningUnitTests())->toBeTrue()
        ->and($command->terminal())->toBe(stream_isatty(STDIN));
});
