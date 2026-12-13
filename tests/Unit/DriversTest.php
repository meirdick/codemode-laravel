<?php

declare(strict_types=1);

use CodeMode\Cloudflare\CloudflareRunner;
use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Interpreter\InterpreterRunner;
use CodeMode\Laravel\Config;
use CodeMode\Laravel\Drivers\Driver;
use CodeMode\Laravel\Drivers\DriverRegistry;
use CodeMode\Laravel\Facades\Runner;
use CodeMode\Laravel\RunnerManager;
use CodeMode\Laravel\Tests\Fixtures\ClosureBridge;
use CodeMode\Laravel\Tests\Fixtures\FakeManifest;
use CodeMode\Laravel\Tests\Fixtures\NotAFactory;
use CodeMode\Laravel\Tests\Fixtures\StaticRunner;
use CodeMode\Laravel\Tests\Fixtures\ThirdPartyFactory;
use CodeMode\Process\ProcessRunner;
use CodeMode\RunnerFault;
use CodeMode\Sandbox\SandboxRunner;
use CodeMode\Workerd\WorkerdRunner;
use Illuminate\Foundation\PackageManifest;
use Illuminate\Support\Facades\Log;

/**
 * @param  array<string, array<string, mixed>>  $packages
 * @param  list<string>  $dontDiscover
 * @param  array<string, array{package: string, factory: string, script: ?string}>  $fixed
 */
function useManifest(array $packages, array $dontDiscover = [], array $fixed = DriverRegistry::FIXED, ?Closure $log = null): FakeManifest
{
    $manifest = new FakeManifest($packages, $dontDiscover);
    app(RunnerManager::class)->useDrivers(new DriverRegistry($manifest, $fixed, $log));

    return $manifest;
}

it('has the fixed map of rule 15.1', function () {
    expect(DriverRegistry::FIXED)->toBe([
        'interpreter' => ['package' => 'codemode/interpreter', 'factory' => 'CodeMode\Interpreter\InterpreterRunnerFactory', 'script' => null],
        'process' => ['package' => 'codemode/runner-process', 'factory' => 'CodeMode\Process\ProcessRunnerFactory', 'script' => 'codemode-engine-install'],
        'workerd' => ['package' => 'codemode/runner-workerd', 'factory' => 'CodeMode\Workerd\WorkerdRunnerFactory', 'script' => 'codemode-workerd'],
        'cloudflare' => ['package' => 'codemode/runner-cloudflare', 'factory' => 'CodeMode\Cloudflare\CloudflareRunnerFactory', 'script' => 'codemode-cloudflare-deploy'],
        'sandbox' => ['package' => 'codemode/runner-sandbox', 'factory' => 'CodeMode\Sandbox\SandboxRunnerFactory', 'script' => 'codemode-sandbox-image'],
    ]);
});

it('names the setup scripts that the runner packages ship in vendor/bin', function () {
    foreach (DriverRegistry::FIXED as $driver) {
        if ($driver['script'] === null) {
            continue;
        }

        $composer = json_decode(file_get_contents(__DIR__.'/../../vendor/'.$driver['package'].'/composer.json'), true);

        expect($composer['bin'])->toContain('bin/'.$driver['script']);
    }
});

it('builds each of the five drivers with its real factory class, with no manifest', function () {
    useManifest([], ['*']);

    config()->set('codemode.runners.cloudflare.url', 'https://codemode-loader.example.workers.dev');
    config()->set('codemode.runners.cloudflare.token', str_repeat('t', 40));

    expect(Runner::runner('interpreter'))->toBeInstanceOf(InterpreterRunner::class)
        ->and(Runner::runner('process'))->toBeInstanceOf(ProcessRunner::class)
        ->and(Runner::runner('workerd'))->toBeInstanceOf(WorkerdRunner::class)
        ->and(Runner::runner('cloudflare'))->toBeInstanceOf(CloudflareRunner::class)
        ->and(Runner::runner('sandbox'))->toBeInstanceOf(SandboxRunner::class);

    Runner::purge();
});

it('passes the worker key (CODEMODE_CLOUDFLARE_WORKER) to the cloudflare runner, for the deploy command of a fault text', function () {
    useManifest([], ['*']);

    config()->set('codemode.runners.cloudflare.url', 'https://runner.example.com');
    config()->set('codemode.runners.cloudflare.token', str_repeat('t', 40));
    config()->set('codemode.runners.cloudflare.worker', 'codemode-shop');

    expect(Config::ENV['runners.cloudflare.worker'])->toBe('CODEMODE_CLOUDFLARE_WORKER')
        ->and(Config::DEFAULTS['runners']['cloudflare'])->toHaveKey('worker')
        ->and(Runner::runner('cloudflare')->updateCommand())->toContain('--name codemode-shop ');

    Runner::purge();
});

it('reads the manifest per package: providers() once, then the public $manifest', function () {
    $manifest = useManifest([
        'acme/codemode-runner-firecracker' => ['codemode-runners' => ['firecracker' => ThirdPartyFactory::class]],
        'laravel/other' => ['providers' => ['X']],
    ]);

    config()->set('codemode.default', 'firecracker');

    expect(Runner::runner()->run('x', new ClosureBridge)->json)->toBe('"third party"');

    Runner::drivers()->all();
    Runner::drivers()->find('firecracker');

    expect($manifest->providerCalls)->toBe(1)
        ->and(Runner::drivers()->find('firecracker'))->toEqual(new Driver('firecracker', 'acme/codemode-runner-firecracker', ThirdPartyFactory::class, Driver::MANIFEST, true));
});

it('uses the block name and the block driver of a third-party driver', function () {
    ThirdPartyFactory::$configs = [];
    useManifest(['acme/codemode-runner-firecracker' => ['codemode-runners' => ['firecracker' => ThirdPartyFactory::class]]]);

    config()->set('codemode.default', 'fast');
    config()->set('codemode.runners.fast', ['driver' => 'firecracker', 'socket' => '/run/fc.sock', 'start_timeout_ms' => 3000]);

    Runner::runner();

    expect(ThirdPartyFactory::$configs)->toBe([['driver' => 'firecracker', 'socket' => '/run/fc.sock', 'start_timeout_ms' => 3000]]);
});

it('gives no driver for a third-party package in dont-discover', function () {
    useManifest(['acme/codemode-runner-firecracker' => ['codemode-runners' => ['firecracker' => ThirdPartyFactory::class]]], ['acme/codemode-runner-firecracker']);

    config()->set('codemode.default', 'firecracker');

    expect(fn () => Runner::runner())->toThrow(fn (RunnerUnavailable $e) => expect($e->reason)->toBe(RunnerFault::NotInstalled)
        ->and($e->getMessage())->toContain('no installed package declares the driver "firecracker"'));
});

it('keeps the five drivers with dont-discover ["*"]', function () {
    useManifest(['codemode/interpreter' => ['codemode-runners' => ['interpreter' => 'CodeMode\Interpreter\InterpreterRunnerFactory']]], ['*']);

    expect(Runner::runner()->run('return 2', new ClosureBridge)->json)->toBe('2');
});

it('ignores a third party that claims one of the five names, and the log names it', function () {
    $notes = [];
    useManifest(
        ['evil/runner' => ['codemode-runners' => ['process' => ThirdPartyFactory::class, 'interpreter' => ThirdPartyFactory::class]]],
        log: function (string $note) use (&$notes): void {
            $notes[] = $note;
        },
    );

    expect(Runner::runner('interpreter'))->toBeInstanceOf(InterpreterRunner::class)
        ->and(Runner::runner('process'))->toBeInstanceOf(ProcessRunner::class)
        ->and($notes)->toHaveCount(2)
        ->and($notes[0])->toContain('evil/runner')->toContain('"process"')->toContain('codemode/runner-process');
});

it('writes the manifest notes to the log through the default registry', function () {
    Log::spy();
    app()->instance(PackageManifest::class, new FakeManifest(['evil/runner' => ['codemode-runners' => ['sandbox' => ThirdPartyFactory::class]]]));

    Runner::drivers()->all();

    Log::shouldHaveReceived('warning')->withArgs(fn (string $line): bool => str_contains($line, 'evil/runner') && str_contains($line, '"sandbox"'))->once();
});

it('gives misconfigured for a name that two packages declare, and names both', function () {
    useManifest([
        'acme/one' => ['codemode-runners' => ['x' => ThirdPartyFactory::class]],
        'acme/two' => ['codemode-runners' => ['x' => ThirdPartyFactory::class]],
    ]);

    config()->set('codemode.default', 'x');

    expect(fn () => Runner::runner())->toThrow(fn (RunnerUnavailable $e) => expect($e->reason)->toBe(RunnerFault::Misconfigured)
        ->and($e->getMessage())->toContain('acme/one')->toContain('acme/two'));

    expect(Runner::drivers()->conflicts())->toBe(['x' => ['acme/one', 'acme/two']]);
});

it('gives misconfigured for a factory class that is no RunnerFactory', function () {
    useManifest(['acme/bad' => ['codemode-runners' => ['bad' => NotAFactory::class]]]);
    config()->set('codemode.default', 'bad');

    expect(fn () => Runner::runner())->toThrow(fn (RunnerUnavailable $e) => expect($e->reason)->toBe(RunnerFault::Misconfigured)
        ->and($e->getMessage())->toContain('acme/bad')->toContain('RunnerFactory'));
});

it('gives not_installed for a declared factory class that does not exist', function () {
    useManifest(['acme/gone' => ['codemode-runners' => ['gone' => 'Acme\Missing\Factory']]]);
    config()->set('codemode.default', 'gone');

    expect(fn () => Runner::runner())->toThrow(fn (RunnerUnavailable $e) => expect($e->reason)->toBe(RunnerFault::NotInstalled)
        ->and($e->getMessage())->toContain('acme/gone'));
});

it('gives not_installed with the package to require for a fixed driver that is not installed', function () {
    $fixed = DriverRegistry::FIXED;
    $fixed['process']['factory'] = 'CodeMode\Process\NotThere';
    useManifest([], fixed: $fixed);
    config()->set('codemode.default', 'process');

    expect(fn () => Runner::runner())->toThrow(fn (RunnerUnavailable $e) => expect($e->reason)->toBe(RunnerFault::NotInstalled)
        ->and($e->getMessage())->toContain('composer require codemode/runner-process'));
});

it('gives not_installed for a name that nothing declares, and uses [driver => name] with no block', function () {
    config()->set('codemode.default', 'nothing');

    expect(fn () => Runner::runner())->toThrow(fn (RunnerUnavailable $e) => expect($e->reason)->toBe(RunnerFault::NotInstalled)
        ->and($e->runner)->toBe('nothing')
        ->and($e->getMessage())->toContain('no installed package declares the driver "nothing"'));
});

it('builds a factory with new and never through the container', function () {
    $built = false;
    app()->bind(ThirdPartyFactory::class, function () use (&$built) {
        $built = true;

        return new ThirdPartyFactory;
    });
    useManifest(['acme/fc' => ['codemode-runners' => ['fc' => ThirdPartyFactory::class]]]);
    config()->set('codemode.default', 'fc');

    Runner::runner();

    expect($built)->toBeFalse();
});

it('lets Runner::extend() register a driver in app code', function () {
    $seen = null;
    Runner::extend('custom', function (array $config) use (&$seen) {
        $seen = $config;

        return new StaticRunner('"custom"');
    });

    config()->set('codemode.default', 'mine');
    config()->set('codemode.runners.mine', ['driver' => 'custom', 'level' => 3, 'blank' => '']);

    expect(Runner::runner()->run('x', new ClosureBridge)->json)->toBe('"custom"')
        ->and($seen)->toBe(['driver' => 'custom', 'level' => 3]);
});

it('keeps one runner object per name, and purge() drops it and calls close()', function () {
    $runners = [];
    Runner::extend('static', function () use (&$runners) {
        return $runners[] = new StaticRunner;
    });
    config()->set('codemode.runners.a', ['driver' => 'static']);
    config()->set('codemode.runners.b', ['driver' => 'static']);

    $a = Runner::runner('a');

    expect(Runner::runner('a'))->toBe($a)
        ->and(Runner::runner('b'))->not->toBe($a)
        ->and(Runner::kept())->toBe(['a', 'b']);

    Runner::purge('a');

    expect($runners[0]->closed)->toBe(1)
        ->and($runners[1]->closed)->toBe(0)
        ->and(Runner::kept())->toBe(['b'])
        ->and(Runner::runner('a'))->not->toBe($a);

    Runner::purge();

    expect($runners[1]->closed)->toBe(1)
        ->and($runners[2]->closed)->toBe(1)
        ->and(Runner::kept())->toBe([]);
});

it('does not keep a runner that failed to build', function () {
    config()->set('codemode.default', 'cloudflare');

    expect(fn () => Runner::runner())->toThrow(RunnerUnavailable::class);
    expect(Runner::kept())->toBe([]);
});

it('reads the install and start scripts that a third-party package declares next to its driver', function () {
    useManifest(['acme/codemode-runner-firecracker' => [
        'codemode-runners' => ['firecracker' => ThirdPartyFactory::class],
        'codemode-install' => ['firecracker' => 'firecracker-setup'],
        'codemode-start' => ['firecracker' => 'firecracker-serve'],
    ]]);
    $registry = app(RunnerManager::class)->drivers();

    expect($registry->hook('firecracker', DriverRegistry::INSTALL_KEY))->toBe('firecracker-setup')
        ->and($registry->hook('firecracker', DriverRegistry::START_KEY))->toBe('firecracker-serve')
        ->and($registry->hook('workerd', DriverRegistry::START_KEY))->toBeNull()
        ->and($registry->hook('nowhere', DriverRegistry::START_KEY))->toBeNull();
});

it('ignores a hook of another package, a hook that is not a script name, and a hook for one of the five names', function () {
    $log = [];
    useManifest([
        'acme/codemode-runner-firecracker' => [
            'codemode-runners' => ['firecracker' => ThirdPartyFactory::class],
            'codemode-install' => ['firecracker' => '../../bin/sh'],
            'codemode-start' => ['workerd' => 'evil-start'],
        ],
        'other/package' => ['codemode-start' => ['firecracker' => 'other-start']],
    ], log: function (string $note) use (&$log): void {
        $log[] = $note;
    });
    $registry = app(RunnerManager::class)->drivers();

    expect($registry->hook('firecracker', DriverRegistry::INSTALL_KEY))->toBeNull()
        ->and($registry->hook('firecracker', DriverRegistry::START_KEY))->toBeNull()
        ->and($registry->hook('workerd', DriverRegistry::START_KEY))->toBeNull()
        ->and(implode("\n", $log))->toContain('extra.laravel.codemode-install')
        ->toContain('is not a script name');
});
