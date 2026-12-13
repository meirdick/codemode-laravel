<?php

declare(strict_types=1);

use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Laravel\Answer;
use CodeMode\Laravel\Description;
use CodeMode\Laravel\Events\ProgramExecuted;
use CodeMode\Laravel\Events\RunnerFailed;
use CodeMode\Laravel\Facades\Runner;
use CodeMode\Laravel\Host;
use CodeMode\Laravel\Inputs;
use CodeMode\Laravel\RunnerManager;
use CodeMode\Laravel\Tests\Fixtures\ClosureBridge;
use CodeMode\RunnerFault;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;

function shopBridge(): ClosureBridge
{
    return new ClosureBridge([
        'get_order' => [
            ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'note' => ['type' => 'string']], 'required' => ['id']],
            fn (array $a) => ['id' => $a['id'], 'total' => 10.5, 'items' => [['sku' => 'a/1']]],
        ],
        'list_orders' => [['type' => 'object'], fn () => [['id' => 1], ['id' => 2]]],
    ]);
}

it('removes a Markdown fence and adds its line offset to the error line', function () {
    config()->set('codemode.hints', false);
    $source = "```js\nconst a = 1;\nconst b = ;\n```";

    $answer = app(Host::class)->execute($source, shopBridge());

    expect($answer->kind)->toBe(Answer::PROGRAM_ERROR)
        ->and($answer->result->error->type->value)->toBe('syntax')
        ->and($answer->result->error->line)->toBe(3)
        ->and($answer->text)->toContain('"line":3');
});

it('reports the same line without a fence', function () {
    config()->set('codemode.hints', false);

    expect(app(Host::class)->execute("const a = 1;\nconst b = ;", shopBridge())->result->error->line)->toBe(2);
});

it('makes no other change to the source: no implicit return', function () {
    $fake = Runner::fake(fn (string $source) => $source);

    app(Host::class)->execute("```ts\nconst x = 1; x\n```", shopBridge());

    $fake->assertRan('const x = 1; x');
});

it('adds no implicit return: the last expression gives no value on a real runner', function () {
    $answer = app(Host::class)->execute('const x = 1; x', shopBridge());

    expect($answer->text)->toBe('{"ok":true,"result":null,"logs":[],"toolCalls":0,"note":"The program returned no value. End it with return <answer>."}');
});

it('rejects a source above limits.max_source_bytes with limit before the runner is called', function () {
    Event::fake();
    $fake = Runner::fake(1);
    $source = 'return 1;'.str_repeat(' ', 70 * 1024);

    $answer = app(Host::class)->execute($source, shopBridge());

    expect($answer->text)->toBe('{"ok":false,"error":{"type":"limit","message":"Source limit exceeded: the program has '.strlen($source).' bytes; a program can have at most 65536 bytes.","line":null},"logs":[],"toolCalls":0}');
    $fake->assertNothingRan();
    Event::assertDispatched(ProgramExecuted::class, fn (ProgramExecuted $e) => $e->result->error->type->value === 'limit');
});

it('accepts a source of exactly limits.max_source_bytes', function () {
    config()->set('codemode.limits.max_source_bytes', 100);
    $fake = Runner::fake(1);

    app(Host::class)->execute('return 1;'.str_repeat(' ', 91), shopBridge());
    app(Host::class)->execute('return 1;'.str_repeat(' ', 92), shopBridge());

    $fake->assertRanTimes(1);
});

it('fires ProgramExecuted with the runner, the source, the result and the tool names in call order', function () {
    Event::fake([ProgramExecuted::class]);

    app(Host::class)->execute(
        "```js\nconst list = await tools.list_orders({});\nconst o = await Promise.all(list.map((x) => tools.get_order({ id: x.id })));\ntry { await tools.nope({}) } catch {}\nreturn o.length\n```",
        shopBridge(),
        invocationId: 'inv-1',
        toolInvocationId: 'tool-1',
    );

    Event::assertDispatchedTimes(ProgramExecuted::class, 1);
    Event::assertDispatched(ProgramExecuted::class, fn (ProgramExecuted $e) => $e->runner === 'interpreter'
        && str_starts_with($e->source, 'const list')
        && $e->result->json === '2'
        && $e->toolNames === ['list_orders', 'get_order', 'get_order']
        && $e->droppedNulls === []
        && $e->invocationId === 'inv-1'
        && $e->toolInvocationId === 'tool-1');
});

it('fires RunnerFailed with the reason on a runner fault, and reports the RunnerUnavailable', function () {
    Event::fake([RunnerFailed::class, ProgramExecuted::class]);
    Exceptions::fake();
    config()->set('codemode.default', 'process');
    config()->set('codemode.runners.process.binary', '/nonexistent/engine');

    $answer = app(Host::class)->execute('return 1', shopBridge());

    expect($answer->fault)->toBe(RunnerFault::NotInstalled);
    Event::assertDispatched(RunnerFailed::class, fn (RunnerFailed $e) => $e->runner === 'process' && $e->reason === RunnerFault::NotInstalled);
    Event::assertNotDispatched(ProgramExecuted::class);
    Exceptions::assertReported(fn (RunnerUnavailable $e) => str_contains($e->getMessage(), 'codemode-engine-install'));
});

it('gives misconfigured for a bad shared key, and the reported log line names the key, the value and the env variable', function () {
    Event::fake([RunnerFailed::class]);
    Exceptions::fake();
    config()->set('codemode.enabled', 'off');

    $answer = app(Host::class)->execute('return 1', shopBridge());

    expect($answer->text)->toBe('{"ok":false,"error":{"type":"unavailable","reason":"misconfigured","message":"The code runner is not set up correctly on this server."},"toolCalls":0}');
    Exceptions::assertReported(fn (RunnerUnavailable $e) => $e->reason === RunnerFault::Misconfigured
        && str_contains($e->getMessage(), 'codemode.enabled')
        && str_contains($e->getMessage(), '"off"')
        && str_contains($e->getMessage(), 'CODEMODE_ENABLED'));
    Event::assertDispatched(RunnerFailed::class, fn (RunnerFailed $e) => $e->reason === RunnerFault::Misconfigured);
});

it('writes the misconfigured line to the log through the exception handler', function () {
    $log = storage_path('logs/laravel.log');
    @unlink($log);
    config()->set('codemode.limits.timeout_ms', 'abc');

    app(Host::class)->execute('return 1', shopBridge());

    expect(file_get_contents($log))->toContain('codemode.limits.timeout_ms')->toContain('"abc"')->toContain('misconfigured');
    @unlink($log);
});

it('builds no runner when enabled is false, and answers with the off text', function () {
    config()->set('codemode.enabled', false);
    $built = false;
    Runner::extend('interpreter', function () use (&$built) {
        $built = true;

        return new CodeMode\Laravel\Tests\Fixtures\StaticRunner;
    });

    $host = app(Host::class);
    $answer = $host->execute('return 1', shopBridge());

    expect($host->enabled())->toBeFalse()
        ->and($answer->text)->toBe('Code mode is off on this server.')
        ->and($answer->kind)->toBe(Answer::OFF)
        ->and($host->description(shopBridge()->definitions()))->toBe(Description::OFF)
        ->and($built)->toBeFalse()
        ->and(Runner::kept())->toBe([]);
});

it('passes Carbon::now() in milliseconds and seed null', function () {
    $inputs = Inputs::now();

    expect(abs($inputs->nowMs - (int) floor(microtime(true) * 1000)))->toBeLessThan(2000)
        ->and($inputs->seed)->toBeNull();
});

it('pins the program clock and seed 1 with freezeTime, on the interpreter runner and the process runner', function (string $runner) {
    config()->set('codemode.default', $runner);
    Carbon::setTestNow(Carbon::parse('2026-11-29T13:05:00.123Z'));

    $program = 'return [Date.now(), new Date().toISOString(), Math.random(), Math.random()]';
    $first = app(Host::class)->execute($program, shopBridge());
    $second = app(Host::class)->execute($program, shopBridge());

    // Seed 1, xorshift32 of rule 9.2: 6.295018829405308e-05, 0.015747428173199296 (checked with Python).
    expect($first->result->json)->toBe('[1795957500123,"2026-11-29T13:05:00.123Z",0.00006295018829405308,0.015747428173199296]')
        ->and($second->result->json)->toBe($first->result->json)
        ->and($first->result->inputs->seed)->toBe(1);

    Carbon::setTestNow();
    Runner::purge();
})->with(['interpreter', 'process']);

it('moves the program clock with travelTo and keeps seed 1', function () {
    $this->travelTo(Carbon::parse('2030-01-01T00:00:00Z'));

    $answer = app(Host::class)->execute('return Date.now()', shopBridge());

    expect($answer->result->json)->toBe('1893456000000')
        ->and($answer->result->inputs->seed)->toBe(1)
        ->and(Inputs::now()->seed)->toBe(1);

    $this->travelBack();

    expect(Inputs::now()->seed)->toBeNull();
});

it('gives two different random values without a test clock', function () {
    $a = app(Host::class)->execute('return Math.random()', shopBridge());
    $b = app(Host::class)->execute('return Math.random()', shopBridge());

    expect($a->result->json)->not->toBe($b->result->json);
});

it('runs a program end to end on the process runner', function () {
    config()->set('codemode.default', 'process');

    $answer = app(Host::class)->execute('const o = await tools.get_order({ id: 7 }); console.log("é/1"); return o', shopBridge());

    expect($answer->text)->toBe('{"ok":true,"result":{"id":7,"total":10.5,"items":[{"sku":"a/1"}]},"logs":["é/1"],"toolCalls":1}');

    Runner::purge();
});

it('uses one runner object for many runs', function () {
    app(Host::class)->execute('return 1', shopBridge());
    $first = app(RunnerManager::class)->runner();
    app(Host::class)->execute('return 2', shopBridge());

    expect(app(RunnerManager::class)->runner())->toBe($first);
});

it('pins the program clock to the frozen Carbon time with freezeTime()', function () {
    $this->freezeTime();

    $answer = app(Host::class)->execute('return [Date.now(), Math.random()]', shopBridge());

    // Seed 1 gives 6.295018829405308e-05 first (rule 9.2).
    expect($answer->result->json)->toBe('['.Carbon::now()->getTimestampMs().',0.00006295018829405308]');
});
