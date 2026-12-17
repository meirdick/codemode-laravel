<?php

declare(strict_types=1);

use CodeMode\Contracts\CodeRunner;
use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Laravel\Drivers\DriverRegistry;
use CodeMode\Laravel\Facades\Runner;
use CodeMode\Laravel\RunnerManager;
use CodeMode\Laravel\Tests\Fixtures\FakeManifest;
use CodeMode\Laravel\Tests\Fixtures\StaticRunner;
use CodeMode\Laravel\Tests\Fixtures\ThirdPartyFactory;
use CodeMode\Laravel\Tests\Fixtures\ThrowingRunner;
use CodeMode\RunnerFault;
use Illuminate\Contracts\Container\Container;

/**
 * The fixed map with only the listed drivers installed.
 *
 * @param  list<string>  $installed
 * @param  array<string, array<string, mixed>>  $packages
 */
function installOnly(array $installed, array $packages = []): void
{
    $fixed = DriverRegistry::FIXED;

    foreach ($fixed as $name => $driver) {
        if (! in_array($name, $installed, true)) {
            $fixed[$name]['factory'] .= 'NotInstalled';
        }
    }

    app(RunnerManager::class)->useDrivers(new DriverRegistry(new FakeManifest($packages), $fixed));
}

it('passes a new install with the five published blocks: only the interpreter installed', function () {
    installOnly(['interpreter']);

    $this->artisan('codemode:runners')
        ->expectsOutputToContain('interpreter (default)')
        ->expectsOutputToContain('not installed (composer require codemode/runner-process)')
        ->expectsOutputToContain('not installed (composer require codemode/runner-workerd)')
        ->expectsOutputToContain('not installed (composer require codemode/runner-cloudflare)')
        ->expectsOutputToContain('not installed (composer require codemode/runner-sandbox)')
        ->assertExitCode(0);
});

it('counts a missing driver as a fault with --all', function () {
    installOnly(['interpreter']);

    $this->artisan('codemode:runners --all')
        ->expectsOutputToContain('not_installed')
        ->expectsOutputToContain('setup: composer require codemode/runner-process')
        ->expectsOutputToContain('setup: vendor/bin/codemode-engine-install')
        ->expectsOutputToContain('setup: composer require codemode/runner-sandbox')
        ->expectsOutputToContain('setup: php artisan codemode:install sandbox')
        ->doesntExpectOutputToContain('setup: vendor/bin/codemode-sandbox-image')
        ->assertExitCode(1);
});

it('runs return 1 on every installed runner: the interpreter and the process runner', function () {
    installOnly(['interpreter', 'process']);

    $this->artisan('codemode:runners')
        ->expectsOutputToContain('process')
        ->doesntExpectOutputToContain('process ...... not installed')
        ->assertExitCode(0);

    expect(Runner::kept())->toBe([]);
});

it('exits 1 for an installed runner with a fault, and prints the reason, the cause and the setup script', function () {
    installOnly(['interpreter', 'workerd']);
    config()->set('codemode.runners.workerd.url', 'http://127.0.0.1:9');
    config()->set('codemode.runners.workerd.start_timeout_ms', 500);

    $this->artisan('codemode:runners')
        // One write can meet only one expectation on Laravel 12, so the expectations do not overlap.
        ->expectsOutputToContain('cause: The workerd runner is unavailable (unreachable)')
        ->expectsOutputToContain('setup: vendor/bin/codemode-workerd')
        ->assertExitCode(1);
});

it('names codemode:start as the next step when the workerd sidecar does not answer', function () {
    installOnly(['interpreter', 'workerd']);
    config()->set('codemode.runners.workerd.url', 'http://127.0.0.1:9');
    config()->set('codemode.runners.workerd.start_timeout_ms', 500);

    $this->artisan('codemode:runners')
        ->expectsOutputToContain('start: php artisan codemode:start')
        ->assertExitCode(1);
});

it('exits 1 for an installed runner whose block is not valid', function () {
    installOnly(['interpreter', 'sandbox']);
    config()->set('codemode.runners.sandbox.provider', 'laravel');

    $this->artisan('codemode:runners')
        ->expectsOutputToContain('cause: The sandbox runner is unavailable (misconfigured)')
        // The Laravel step, not the bare image script: without --build it exits 1.
        ->expectsOutputToContain('setup: php artisan codemode:install sandbox')
        ->doesntExpectOutputToContain('setup: vendor/bin/codemode-sandbox-image')
        ->assertExitCode(1);

    $this->artisan('codemode:runners')->expectsOutputToContain('CODEMODE_SANDBOX_PROVIDER')->assertExitCode(1);
});

it('exits 1 when the default runner is not installed, also without --all', function () {
    installOnly(['interpreter']);
    config()->set('codemode.default', 'process');

    $this->artisan('codemode:runners')
        ->expectsOutputToContain('process (default)')
        ->expectsOutputToContain('not_installed')
        ->assertExitCode(1);
});

it('exits 1 for a config that is not valid', function () {
    config()->set('codemode.limits.timeout_ms', 'abc');

    $this->artisan('codemode:runners')
        ->expectsOutputToContain('codemode.limits.timeout_ms')
        ->assertExitCode(1);
});

it('lists third-party drivers and configured blocks', function () {
    installOnly(['interpreter'], ['acme/codemode-runner-firecracker' => ['codemode-runners' => ['firecracker' => ThirdPartyFactory::class]]]);
    config()->set('codemode.runners.fast', ['driver' => 'firecracker']);
    config()->set('codemode.runners.gone', ['driver' => 'nowhere']);

    $this->artisan('codemode:runners')
        ->expectsOutputToContain('acme/codemode-runner-firecracker')
        ->expectsOutputToContain('fast')
        ->expectsOutputToContain('not installed (no installed package declares the driver nowhere)')
        ->assertExitCode(1);
});

it('runs a block of a third-party driver: a wrong value is a fault', function () {
    installOnly(['interpreter'], ['acme/codemode-runner-firecracker' => ['codemode-runners' => ['firecracker' => ThirdPartyFactory::class]]]);
    config()->set('codemode.runners.fast', ['driver' => 'firecracker']);

    // ThirdPartyFactory gives the value "third party", not 1.
    $this->artisan('codemode:runners')
        ->expectsOutputToContain('the program "return 1" gave the value "third party"')
        ->assertExitCode(1);
});

it('builds no runner when code mode is off', function () {
    config()->set('codemode.enabled', false);
    $built = false;
    Runner::extend('interpreter', function () use (&$built) {
        $built = true;

        return new StaticRunner;
    });

    $this->artisan('codemode:runners')
        ->expectsOutputToContain('Code mode is off')
        ->assertExitCode(0);

    expect($built)->toBeFalse();
});

it('closes the runners that it built', function () {
    $runner = new StaticRunner;
    installOnly(['interpreter']);
    Runner::extend('interpreter', fn () => $runner);

    $this->artisan('codemode:runners')->assertExitCode(0);

    expect($runner->runs)->toBe(1)
        ->and($runner->closed)->toBe(1);
});

it('shows the bwrap setting of a workerd block', function (mixed $setting, string $line) {
    installOnly(['interpreter', 'workerd']);
    Runner::extend('workerd', fn () => new StaticRunner);
    config()->set('codemode.runners.workerd.bwrap', $setting);

    $this->artisan('codemode:runners')
        ->expectsOutputToContain($line)
        ->assertExitCode(0);
})->with([
    'on' => [true, 'bwrap setting: on (codemode:start without --no-bwrap uses bwrap, or fails)'],
    'off' => [false, 'bwrap setting: off (codemode:start without --bwrap does not use bwrap)'],
    'not set' => [null, 'bwrap setting: not set (codemode:start tries bwrap)'],
    '1 (rule 14.6)' => [1, 'bwrap setting: on (codemode:start without --no-bwrap uses bwrap, or fails)'],
    '"1"' => ['1', 'bwrap setting: on (codemode:start without --no-bwrap uses bwrap, or fails)'],
    '0' => [0, 'bwrap setting: off (codemode:start without --bwrap does not use bwrap)'],
    '"0"' => ['0', 'bwrap setting: off (codemode:start without --bwrap does not use bwrap)'],
    '"false"' => ['false', 'bwrap setting: off (codemode:start without --bwrap does not use bwrap)'],
]);

it('shows the bwrap setting, and makes no claim about a running sidecar', function (mixed $setting) {
    installOnly(['interpreter', 'workerd']);
    Runner::extend('workerd', fn () => new StaticRunner);
    config()->set('codemode.runners.workerd.bwrap', $setting);

    $this->artisan('codemode:runners')
        ->doesntExpectOutputToContain('runs workerd in bwrap')
        ->doesntExpectOutputToContain('bwrap: ')
        ->assertExitCode(0);
})->with(['on' => true, 'not set' => null]);

it('says that codemode:start cannot read the bwrap setting when the block has no bwrap key', function () {
    installOnly(['interpreter', 'workerd']);
    Runner::extend('workerd', fn () => new StaticRunner);
    $block = config('codemode.runners.workerd');
    unset($block['bwrap']);
    config()->set('codemode.runners.workerd', $block);

    $this->artisan('codemode:runners')
        ->expectsOutputToContain("bwrap setting: not read (the block has no 'bwrap' key)")
        ->assertExitCode(0);
});

it('shows no bwrap line for a runner that is not workerd', function () {
    installOnly(['interpreter', 'cloudflare']);
    Runner::extend('cloudflare', fn () => new StaticRunner);

    $this->artisan('codemode:runners')
        ->doesntExpectOutputToContain('bwrap')
        ->assertExitCode(0);
});

// Blocks that are not set up (rule 14.32)

/** A manager that records each runner it builds, and refuses to build the named ones. */
function spyManager(array $refuse = []): RunnerManager
{
    $spy = new class(app(), $refuse) extends RunnerManager
    {
        /** @var list<string|null> */
        public array $built = [];

        public function __construct(Container $container, private array $refuse)
        {
            parent::__construct($container);
        }

        public function runner(?string $name = null): CodeRunner
        {
            $this->built[] = $name;

            if (in_array($name, $this->refuse, true)) {
                throw new LogicException("The command built the runner {$name}: a probe would connect.");
            }

            return parent::runner($name);
        }
    };
    app()->instance(RunnerManager::class, $spy);

    return $spy;
}

it('shows a workerd block with no URL and no token as not set up, builds no runner for it and exits 0', function () {
    $spy = spyManager(['workerd']);
    installOnly(['interpreter', 'workerd']);

    $this->artisan('codemode:runners')
        ->expectsOutputToContain('not set up (php artisan codemode:install workerd)')
        ->doesntExpectOutputToContain('unreachable')
        ->assertExitCode(0);

    // The block makes no connect: the command never built its runner.
    expect($spy->built)->toBe(['interpreter']);
});

it('shows a cloudflare block with no URL and no token as not set up, and exits 0', function () {
    $spy = spyManager(['cloudflare']);
    installOnly(['interpreter', 'cloudflare']);

    $this->artisan('codemode:runners')
        ->expectsOutputToContain('not set up (php artisan codemode:install cloudflare)')
        ->doesntExpectOutputToContain('misconfigured')
        ->assertExitCode(0);

    expect($spy->built)->toBe(['interpreter']);
});

it('passes an app with only the cloudflare runner: workerd is installed with it and not set up', function () {
    $spy = spyManager(['workerd']);
    installOnly(['interpreter', 'workerd', 'cloudflare']);
    config()->set('codemode.default', 'cloudflare');
    config()->set('codemode.runners.cloudflare.url', 'https://codemode-runner.example.workers.dev');
    config()->set('codemode.runners.cloudflare.token', str_repeat('b', 64));
    Runner::extend('cloudflare', fn () => new StaticRunner);

    $this->artisan('codemode:runners')
        ->expectsOutputToContain('not set up (php artisan codemode:install workerd)')
        ->assertExitCode(0);

    expect($spy->built)->not->toContain('workerd');
});

it('runs a workerd block that is set up', function (string $how) {
    installOnly(['interpreter', 'workerd']);
    $runner = new StaticRunner;
    Runner::extend('workerd', fn () => $runner);
    match ($how) {
        'token' => config()->set('codemode.runners.workerd.token', str_repeat('a', 64)),
        'url' => config()->set('codemode.runners.workerd.url', 'unix:///tmp/cm-none/workerd.sock'),
        'url from the env' => outsideEnv('CODEMODE_WORKERD_URL', 'http://127.0.0.1:8787'),
    };

    $this->artisan('codemode:runners')
        ->doesntExpectOutputToContain('not set up')
        ->assertExitCode(0);

    expect($runner->runs)->toBe(1);
    removeOutsideEnv();
})->with(['token', 'url', 'url from the env']);

it('runs the default runner also when it is not set up', function () {
    installOnly(['interpreter', 'workerd']);
    config()->set('codemode.default', 'workerd');
    $runner = new StaticRunner;
    Runner::extend('workerd', fn () => $runner);

    $this->artisan('codemode:runners')->assertExitCode(0);

    expect($runner->runs)->toBe(1);
});

it('runs a block that is not set up with --all', function () {
    installOnly(['interpreter', 'workerd']);
    $runner = new StaticRunner;
    Runner::extend('workerd', fn () => $runner);

    $this->artisan('codemode:runners --all')
        ->doesntExpectOutputToContain('not set up')
        ->assertExitCode(1); // --all: the missing drivers count

    expect($runner->runs)->toBe(1);
});

it('names codemode:install cloudflare for a default cloudflare runner with no URL and no token', function () {
    installOnly(['interpreter', 'cloudflare']);
    config()->set('codemode.default', 'cloudflare');

    $this->artisan('codemode:runners')
        ->expectsOutputToContain('setup: php artisan codemode:install cloudflare')
        ->assertExitCode(1);
});

// The setup lines of a cloudflare fault: a command that is safe to follow

function cloudflareFault(RunnerFault $reason, string $cause = 'the cause'): void
{
    installOnly(['interpreter', 'cloudflare']);
    config()->set('codemode.runners.cloudflare.url', 'https://codemode-shop.example.workers.dev');
    config()->set('codemode.runners.cloudflare.token', str_repeat('b', 64));
    Runner::extend('cloudflare', fn () => new ThrowingRunner(
        new RunnerUnavailable('cloudflare', $reason, $cause),
    ));
}

it('names a deploy with a new token, not --keep-token, for a Worker with no RUNNER_TOKEN (HTTP 503)', function () {
    cloudflareFault(RunnerFault::Misconfigured, 'The loader has no RUNNER_TOKEN and refuses every run (HTTP 503).');
    $env = app()->environmentFilePath();

    $this->artisan('codemode:runners')
        ->expectsOutputToContain("vendor/bin/codemode-cloudflare-deploy --name codemode-shop --env-file {$env}")
        ->expectsOutputToContain('new token')
        ->doesntExpectOutputToContain('--keep-token')
        ->assertExitCode(1);
});

it('names the Worker of the URL and the env file after an auth fault, and never the bare deploy script', function () {
    cloudflareFault(RunnerFault::Auth);
    $env = app()->environmentFilePath();

    $this->artisan('codemode:runners')
        ->expectsOutputToContain('the token of the app server that deployed the Worker last')
        ->expectsOutputToContain("vendor/bin/codemode-cloudflare-deploy --name codemode-shop --env-file {$env}")
        ->doesntExpectOutputToContain('setup: vendor/bin/codemode-cloudflare-deploy')
        ->assertExitCode(1);
});

it('names --keep-token and the Worker of the URL after a misconfigured fault of the loader version', function () {
    cloudflareFault(RunnerFault::Misconfigured, 'The loader speaks loader-3/harness-3, this runner needs loader-5/harness-5. Update the loader: vendor/bin/codemode-cloudflare-deploy --keep-token --name codemode-shop (with CLOUDFLARE_ACCOUNT_ID set).');

    $this->artisan('codemode:runners')
        ->expectsOutputToContain('vendor/bin/codemode-cloudflare-deploy --keep-token --name codemode-shop --env-file')
        ->assertExitCode(1);
});

it('gives a name that the deploy script refuses when the URL names no Worker', function () {
    cloudflareFault(RunnerFault::Auth);
    config()->set('codemode.runners.cloudflare.url', 'https://runner.example.com');

    $this->artisan('codemode:runners')
        ->expectsOutputToContain('--name NAME --env-file')
        ->assertExitCode(1);
});

// A redeploy line only for a fault that a redeploy fixes (the fresh-app check of 2026-12-13)

it('names no redeploy for a fault that a redeploy does not fix, and names its own fix', function (RunnerFault $reason, string $cause, string $fix) {
    cloudflareFault($reason, $cause);

    $this->artisan('codemode:runners')
        ->expectsOutputToContain($fix)
        ->doesntExpectOutputToContain('vendor/bin/codemode-cloudflare-deploy')
        ->assertExitCode(1);
})->with([
    'max_memory_bytes above the cap' => [RunnerFault::Misconfigured, 'max_memory_bytes is 268435456; the Cloudflare runner takes at most 134217728 (the platform cap is 128 MB for each isolate).', 'CODEMODE_MAX_MEMORY_BYTES'],
    'a refusal of the platform' => [RunnerFault::Capacity, 'The platform refused to start a Dynamic Worker: Too many dynamic workers.', 'not the daily cap'],
    'a block that is not valid' => [RunnerFault::Misconfigured, 'the runner cloudflare cannot be built: InvalidArgumentException: The Cloudflare runner needs an https:// URL.', 'CODEMODE_CLOUDFLARE_URL'],
]);

it('names a redeploy with --daily-cap for the daily cap', function () {
    cloudflareFault(RunnerFault::Capacity, 'The daily cap of 1000 Dynamic Workers is reached for 2026-12-13 (UTC). The operator can raise MAX_DYNAMIC_WORKERS_PER_DAY.');

    $this->artisan('codemode:runners')
        ->expectsOutputToContain('vendor/bin/codemode-cloudflare-deploy --keep-token --daily-cap N --name codemode-shop --env-file')
        ->assertExitCode(1);
});

it('names the Worker of the env file when the URL names no Worker', function () {
    cloudflareFault(RunnerFault::Auth);
    config()->set('codemode.runners.cloudflare.url', 'https://runner.example.com');
    $dir = setupApp("APP_NAME=Laravel\nCODEMODE_CLOUDFLARE_WORKER=codemode-blog\n");

    try {
        $this->artisan('codemode:runners')
            ->expectsOutputToContain("vendor/bin/codemode-cloudflare-deploy --name codemode-blog --env-file {$dir}/.env")
            ->doesntExpectOutputToContain('--name NAME')
            ->assertExitCode(1);
    } finally {
        removeSetupApps();
    }
});

// The setup line of a process fault: the Laravel install command (the fresh-app check of 2026-12-13)

it('names php artisan codemode:install process for a missing engine of the process runner', function () {
    installOnly(['interpreter', 'process']);
    config()->set('codemode.default', 'process');
    config()->set('codemode.runners.process.binary', '/nonexistent/vendor/codemode/runner-process/bin/codemode-engine');

    $this->artisan('codemode:runners')
        ->expectsOutputToContain('not_installed')
        ->expectsOutputToContain('setup: php artisan codemode:install process')
        ->doesntExpectOutputToContain('setup: vendor/bin/codemode-engine-install')
        ->assertExitCode(1);
});

it('names an absolute CODEMODE_PROCESS_BINARY for a relative engine path', function () {
    installOnly(['interpreter', 'process']);
    config()->set('codemode.default', 'process');
    config()->set('codemode.runners.process.binary', 'bin/codemode-engine');

    $this->artisan('codemode:runners')
        ->expectsOutputToContain('misconfigured')
        ->expectsOutputToContain('setup: set CODEMODE_PROCESS_BINARY to the absolute path of the engine')
        ->assertExitCode(1);
});
