<?php

declare(strict_types=1);

use CodeMode\Contracts\ToolBridge;
use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Laravel\Answer;
use CodeMode\Laravel\Facades\Runner;
use CodeMode\Laravel\Host;
use CodeMode\Laravel\Testing\FakeRunner;
use CodeMode\Laravel\Tests\Fixtures\ClosureBridge;
use CodeMode\RunInputs;
use CodeMode\RunnerFault;
use CodeMode\RunResult;
use Illuminate\Support\Facades\Exceptions;
use PHPUnit\Framework\AssertionFailedError;

function fakeBridge(): ClosureBridge
{
    return new ClosureBridge(['get_user' => [['type' => 'object'], fn (array $a) => ['id' => $a['id'] ?? 0, 'name' => 'Ada']]]);
}

it('replaces the runner with a fake that gives a value', function () {
    $fake = Runner::fake(['total' => 3]);

    $answer = app(Host::class)->execute("```js\nreturn 1;\n```", fakeBridge());

    expect($fake)->toBeInstanceOf(FakeRunner::class)
        ->and($answer->text)->toBe('{"ok":true,"result":{"total":3},"logs":[],"toolCalls":0}');

    $fake->assertRan('return 1;');
    $fake->assertRanTimes(1);
});

it('gives a RunResult as it is', function () {
    Runner::fake(RunResult::success('"x"', new RunInputs(1, 1), logs: ['l']));

    expect(app(Host::class)->execute('x', fakeBridge())->text)->toBe('{"ok":true,"result":"x","logs":["l"],"toolCalls":0}');
});

it('runs a closure with the source and the bridge, and counts its tool calls', function () {
    $fake = Runner::fake(fn (string $source, ToolBridge $bridge) => $bridge->call('get_user', ['id' => 4]));

    $answer = app(Host::class)->execute('return await tools.get_user({ id: 4 })', fakeBridge());

    expect($answer->text)->toBe('{"ok":true,"result":{"id":4,"name":"Ada"},"logs":[],"toolCalls":1}');

    $fake->assertRan(fn (string $source, ToolBridge $bridge) => str_contains($source, 'get_user') && $bridge instanceof ClosureBridge);
});

it('turns an uncaught ToolCallFailed of the closure into a tool error', function () {
    Runner::fake(fn (string $source, ToolBridge $bridge) => $bridge->call('nope', []));
    config()->set('codemode.hints', false);

    expect(app(Host::class)->execute('x', fakeBridge())->text)
        ->toBe('{"ok":false,"error":{"type":"tool","message":"tools.nope is not a tool of this run. Call only the tools of the execute_code description.","line":null},"logs":[],"toolCalls":1}');
});

it('lets the closure throw a runner fault', function () {
    Exceptions::fake();
    Runner::fake(fn () => throw new RunnerUnavailable('fake', RunnerFault::Capacity));

    expect(app(Host::class)->execute('x', fakeBridge())->kind)->toBe(Answer::UNAVAILABLE);
});

it('asserts that nothing ran', function () {
    $fake = Runner::fake();

    $fake->assertNothingRan();

    app(Host::class)->execute('return null', fakeBridge());

    expect(fn () => $fake->assertNothingRan())->toThrow(AssertionFailedError::class);
});

it('fails assertRan and assertRanTimes when they do not hold', function () {
    $fake = Runner::fake(1);
    app(Host::class)->execute('return 1', fakeBridge());

    expect(fn () => $fake->assertRan('return 2'))->toThrow(AssertionFailedError::class)
        ->and(fn () => $fake->assertRan(fn () => false))->toThrow(AssertionFailedError::class)
        ->and(fn () => $fake->assertRanTimes(2))->toThrow(AssertionFailedError::class);
});

it('serves every runner name', function () {
    $fake = Runner::fake();

    expect(Runner::runner('process'))->toBe($fake)
        ->and(Runner::runner())->toBe($fake);
});

it('passes the limits and the inputs to the fake', function () {
    config()->set('codemode.limits.max_tool_calls', 9);
    $fake = Runner::fake();

    app(Host::class)->execute('return 1', fakeBridge());

    expect($fake->runs()[0]['limits']->maxToolCalls)->toBe(9)
        ->and($fake->runs()[0]['inputs']->nowMs)->toBeInt();
});
