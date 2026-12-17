<?php

declare(strict_types=1);

use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Laravel\Config;
use CodeMode\Laravel\Drivers\DriverRegistry;
use CodeMode\Laravel\Facades\Runner;
use CodeMode\Laravel\InvalidConfig;
use CodeMode\Laravel\RunnerManager;
use CodeMode\Laravel\Settings;
use CodeMode\Laravel\Tests\Fixtures\ClosureBridge;
use CodeMode\Laravel\Tests\Fixtures\FakeManifest;
use CodeMode\Laravel\Tests\Fixtures\ThirdPartyFactory;
use CodeMode\RunnerFault;
use CodeMode\Sandbox\Image;
use Illuminate\Support\Facades\Exceptions;

/**
 * The published file with each env() call replaced by its default, as PHP data.
 *
 * @return array<string, mixed>
 */
function publishedWithEnvDefaults(string $source): array
{
    $count = 0;
    $replaced = preg_replace_callback(
        "/\\benv\\(\\s*'([A-Z0-9_]+)'\\s*(?:,\\s*([^()]*?))?\\s*\\)/",
        function (array $m) use (&$count): string {
            $count++;

            return ($m[2] ?? '') === '' ? 'null' : $m[2];
        },
        $source,
    );

    expect($count)->toBe(17);

    return eval('?>'.$replaced);
}

it('has DEFAULTS equal to the published file with each env() call replaced by its default', function () {
    $source = file_get_contents(Config::path());

    expect(publishedWithEnvDefaults($source))->toBe(Config::DEFAULTS);
});

it('fails the DEFAULTS check when only the published file changes', function () {
    $source = str_replace("env('CODEMODE_MAX_TOOL_CALLS', 50)", "env('CODEMODE_MAX_TOOL_CALLS', 51)", file_get_contents(Config::path()));

    expect(publishedWithEnvDefaults($source))->not->toBe(Config::DEFAULTS);

    $source = str_replace("env('CODEMODE_RUNNER', 'interpreter')", "env('CODEMODE_RUNNER', 'process')", file_get_contents(Config::path()));

    expect(publishedWithEnvDefaults($source))->not->toBe(Config::DEFAULTS);
});

it('names an env variable in Config::ENV for each env() call of the published file', function () {
    preg_match_all("/env\\('([A-Z0-9_]+)'/", file_get_contents(Config::path()), $m);

    expect($m[1])->toEqualCanonicalizing(array_values(Config::ENV));

    foreach ($m[1] as $name) {
        expect($name)->toStartWith('CODEMODE_');
    }
});

it('merges the package file under the key codemode', function () {
    expect(config('codemode'))->toBe(Config::DEFAULTS);
});

it('restores a blank value from DEFAULTS at any depth', function () {
    config()->set('codemode.default', '');
    config()->set('codemode.enabled', '');
    config()->set('codemode.runners.workerd.url', '');
    config()->set('codemode.runners.workerd.token', '');
    config()->set('codemode.limits.timeout_ms', '');

    $blankless = Config::withoutBlanks(config('codemode'));

    expect($blankless['default'])->toBe('interpreter')
        ->and($blankless['enabled'])->toBeTrue()
        ->and($blankless['runners']['workerd']['url'])->toBe('http://127.0.0.1:8787')
        ->and($blankless['runners']['workerd'])->toHaveKey('token')
        ->and($blankless['runners']['workerd']['token'])->toBeNull()
        ->and($blankless['limits']['timeout_ms'])->toBe(10000);

    $settings = Runner::settings();

    expect($settings->default)->toBe('interpreter')
        ->and($settings->limits->timeoutMs)->toBe(10000);
});

it('removes a blank key that DEFAULTS does not have, so the factory never gets an empty string', function () {
    ThirdPartyFactory::$configs = [];
    app(RunnerManager::class)->useDrivers(new DriverRegistry(new FakeManifest([
        'acme/codemode-runner-firecracker' => ['codemode-runners' => ['firecracker' => ThirdPartyFactory::class]],
    ])));

    config()->set('codemode.default', 'fire');
    config()->set('codemode.runners.fire', ['driver' => 'firecracker', 'socket' => '', 'start_timeout_ms' => '']);
    config()->set('codemode.runners.deep', ['driver' => 'firecracker', 'nested' => ['a' => '', 'b' => ['c' => '']]]);

    Runner::runner();

    expect(ThirdPartyFactory::$configs)->toBe([['driver' => 'firecracker']]);

    $blankless = Config::withoutBlanks(config('codemode'));

    expect($blankless['runners']['deep'])->toBe(['driver' => 'firecracker', 'nested' => ['b' => []]]);
});

it('gives the default runner for a blank CODEMODE_RUNNER', function () {
    config()->set('codemode.default', '');

    $result = Runner::runner()->run('return 1', new ClosureBridge);

    expect(Runner::kept())->toBe(['interpreter'])
        ->and($result->json)->toBe('1');
});

dataset('bad shared keys', [
    'enabled not a boolean' => ['enabled', 'yes', 'codemode.enabled', 'CODEMODE_ENABLED'],
    'enabled a number other than 0 and 1' => ['enabled', 2, 'codemode.enabled', 'CODEMODE_ENABLED'],
    'default not a name' => ['default', ['x'], 'codemode.default', 'CODEMODE_RUNNER'],
    'timeout below 100' => ['limits.timeout_ms', 50, 'codemode.limits.timeout_ms', 'CODEMODE_TIMEOUT_MS'],
    'timeout not digits' => ['limits.timeout_ms', 'abc', 'codemode.limits.timeout_ms', 'CODEMODE_TIMEOUT_MS'],
    'tool calls zero' => ['limits.max_tool_calls', 0, 'codemode.limits.max_tool_calls', 'CODEMODE_MAX_TOOL_CALLS'],
    'source bytes zero' => ['limits.max_source_bytes', 0, 'codemode.limits.max_source_bytes', 'CODEMODE_MAX_SOURCE_BYTES'],
    'unknown limit' => ['limits.max_steps', 5, 'codemode.limits.max_steps', null],
    'description below 4096' => ['description_bytes', 4095, 'codemode.description_bytes', 'CODEMODE_DESCRIPTION_BYTES'],
    'hints not a boolean' => ['hints', 'yes', 'codemode.hints', null],
    'fixes unknown key' => ['fixes.return_last_expression', true, 'codemode.fixes.return_last_expression', null],
    'null_as_absent not a boolean' => ['fixes.null_as_absent', 'on', 'codemode.fixes.null_as_absent', null],
    'unknown top key' => ['runner', 'process', 'codemode.runner', null],
    'block without driver' => ['runners.interpreter', ['max_steps' => 5], 'codemode.runners.interpreter.driver', null],
    'block start_timeout_ms bad' => ['runners.interpreter.start_timeout_ms', -1, 'codemode.runners.interpreter.start_timeout_ms', null],
]);

it('turns a bad shared key into misconfigured, and the log names the key, the value and the env variable', function (string $key, mixed $value, string $named, ?string $env) {
    Exceptions::fake();
    config()->set("codemode.{$key}", $value);

    try {
        Runner::runner();
        $this->fail('No RunnerUnavailable.');
    } catch (RunnerUnavailable $e) {
        expect($e->reason)->toBe(RunnerFault::Misconfigured)
            ->and($e->getMessage())->toContain($named)
            ->and($e->getMessage())->toContain('(value ');

        if ($env !== null) {
            expect($e->getMessage())->toContain($env);
        }
    }
})->with('bad shared keys');

it('names the env variable of a factory key in the misconfigured message', function () {
    config()->set('codemode.default', 'sandbox');
    config()->set('codemode.runners.sandbox.provider', 'laravel');

    try {
        Runner::runner();
        $this->fail('No RunnerUnavailable.');
    } catch (RunnerUnavailable $e) {
        expect($e->reason)->toBe(RunnerFault::Misconfigured)
            ->and($e->getMessage())->toContain('runners.sandbox')
            ->and($e->getMessage())->toContain('laravel')
            ->and($e->getMessage())->toContain('CODEMODE_SANDBOX_PROVIDER')
            ->and($e->getPrevious())->toBeInstanceOf(InvalidArgumentException::class);
    }
});

it('turns an unknown key of a project block into misconfigured', function () {
    config()->set('codemode.default', 'workerd');
    config()->set('codemode.runners.workerd.grace_ms', 1000);

    expect(fn () => Runner::runner())->toThrow(fn (RunnerUnavailable $e) => expect($e->reason)->toBe(RunnerFault::Misconfigured)
        ->and($e->getMessage())->toContain('grace_ms'));
});

it('has the image tag of the sandbox package as the default image (rule 15.6)', function () {
    expect(Config::DEFAULTS['runners']['sandbox']['image'])->toBe(Image::TAG)
        ->and(Config::DEFAULTS['runners']['sandbox']['image'])->toBe('codemode-sandbox:0.2');
});

it('has no clock and no seed in the config', function () {
    $flat = json_encode(Config::DEFAULTS);

    expect($flat)->not->toContain('"now"')
        ->and($flat)->not->toContain('"seed"');
});

it('gives Runner::enabled() false for false, 0, "0" and "false"; blank and other values are on (rules 14.4, 14.6, 14.8)', function (mixed $value, bool $enabled) {
    config()->set('codemode.enabled', $value);

    expect(Runner::enabled())->toBe($enabled);
})->with([
    'false' => [false, false],
    'integer 0' => [0, false],
    'string "0"' => ['0', false],
    'string "false"' => ['false', false],
    'true' => [true, true],
    'integer 1' => [1, true],
    'string "1"' => ['1', true],
    'string "true"' => ['true', true],
    'blank' => ['', true],
    'not a boolean' => ['yes', true],
]);

it('reads each boolean setting from true, false, 1, 0, "1", "0", "true" and "false" (rule 14.6)', function (mixed $value, bool $expected) {
    $settings = Settings::from(['enabled' => $value, 'hints' => $value, 'fixes' => ['null_as_absent' => $value]]);

    expect($settings->enabled)->toBe($expected)
        ->and($settings->hints)->toBe($expected)
        ->and($settings->nullAsAbsent)->toBe($expected);
})->with([
    'true' => [true, true],
    'integer 1' => [1, true],
    'string "1"' => ['1', true],
    'string "true"' => ['true', true],
    'false' => [false, false],
    'integer 0' => [0, false],
    'string "0"' => ['0', false],
    'string "false"' => ['false', false],
]);

it('refuses each other value of a boolean setting with the text "must be true or false" (rule 14.6)', function (string $key, mixed $value) {
    $config = str_starts_with($key, 'fixes.') ? ['fixes' => [substr($key, 6) => $value]] : [$key => $value];

    expect(fn () => Settings::from($config))->toThrow(InvalidConfig::class, "Config key codemode.{$key} ".InvalidConfig::show($value).' must be true or false.');
})->with([
    'enabled yes' => ['enabled', 'yes'],
    'enabled on' => ['enabled', 'on'],
    'enabled 2' => ['enabled', 2],
    'hints TRUE' => ['hints', 'TRUE'],
    'hints 1.0' => ['hints', 1.0],
    'null_as_absent no' => ['fixes.null_as_absent', 'no'],
]);

it('turns code mode off for the env line CODEMODE_ENABLED=0 (rules 14.4, 14.8)', function (string $line) {
    putenv("CODEMODE_ENABLED={$line}");

    try {
        $config = require Config::path();
    } finally {
        putenv('CODEMODE_ENABLED');
    }

    config()->set('codemode', $config);

    expect(Runner::enabled())->toBeFalse()
        ->and(Runner::settings()->enabled)->toBeFalse();
})->with(['0', 'false']);

// Q1: an app sets the limits and the description size with env lines, with
// no published file (rule 14.4).

dataset('limit env names', [
    'timeout' => ['CODEMODE_TIMEOUT_MS', 'limits.timeout_ms', '2500', 'timeoutMs', 2500],
    'tool calls' => ['CODEMODE_MAX_TOOL_CALLS', 'limits.max_tool_calls', '12', 'maxToolCalls', 12],
    'output' => ['CODEMODE_MAX_OUTPUT_BYTES', 'limits.max_output_bytes', '4096', 'maxOutputBytes', 4096],
    'memory' => ['CODEMODE_MAX_MEMORY_BYTES', 'limits.max_memory_bytes', '33554432', 'maxMemoryBytes', 33554432],
    'source' => ['CODEMODE_MAX_SOURCE_BYTES', 'limits.max_source_bytes', '20000', null, 20000],
    'description' => ['CODEMODE_DESCRIPTION_BYTES', 'description_bytes', '8192', null, 8192],
]);

it('reads each limit and the description size from its env name', function (string $env, string $key, string $value, ?string $field, int $expected) {
    putenv("{$env}={$value}");

    try {
        $config = require Config::path();
    } finally {
        putenv($env);
    }

    expect(data_get($config, $key))->toBe($value)
        ->and(Config::envFor($key))->toBe($env);

    $settings = Settings::from(Config::withoutBlanks($config));

    expect(match ($key) {
        'limits.max_source_bytes' => $settings->maxSourceBytes,
        'description_bytes' => $settings->descriptionBytes,
        default => $settings->limits->{$field},
    })->toBe($expected);
})->with('limit env names');

it('gives the default for a blank limit env line', function () {
    putenv('CODEMODE_MAX_TOOL_CALLS=');

    try {
        $config = require Config::path();
    } finally {
        putenv('CODEMODE_MAX_TOOL_CALLS');
    }

    expect(Settings::from(Config::withoutBlanks($config))->limits->maxToolCalls)->toBe(50);
});

// Fault A: description_bytes is null by default, and each host has its own
// default (rule 14.29). A set value still has the minimum of 4096.

it('has no description_bytes value by default, also for a blank env line', function () {
    expect(Config::DEFAULTS['description_bytes'])->toBeNull()
        ->and(Settings::from(Config::DEFAULTS)->descriptionBytes)->toBeNull();

    putenv('CODEMODE_DESCRIPTION_BYTES=');

    try {
        $config = require Config::path();
    } finally {
        putenv('CODEMODE_DESCRIPTION_BYTES');
    }

    expect(Settings::from(Config::withoutBlanks($config))->descriptionBytes)->toBeNull()
        ->and(Settings::from(['description_bytes' => 16384])->descriptionBytes)->toBe(16384)
        ->and(fn () => Settings::from(['description_bytes' => 4095]))->toThrow(InvalidConfig::class);
});

it('names codemode:install in the comments of the published config, never the bare deploy script, and gives the sandbox install as for each runner', function () {
    $source = (string) file_get_contents(dirname(__DIR__, 2).'/config/codemode.php');

    // Run as it is, the bare script deploys or rotates the Worker codemode-runner.
    expect(preg_match('#vendor/bin/codemode-cloudflare-deploy(?! --)#', $source))->toBe(0)
        ->and($source)->toContain('php artisan codemode:install cloudflare')
        ->and($source)->toContain('composer require codemode/runner-sandbox; php artisan codemode:install sandbox')
        ->and($source)->not->toContain('not released');
});
