<?php

declare(strict_types=1);

use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Exceptions\ToolCallFailed;
use CodeMode\Laravel\Answer;
use CodeMode\Laravel\Bridge\HostBridge;
use CodeMode\Laravel\Drivers\DriverRegistry;
use CodeMode\Laravel\Envelope;
use CodeMode\Laravel\Events\ProgramExecuted;
use CodeMode\Laravel\Events\RunnerFailed;
use CodeMode\Laravel\Facades\Runner;
use CodeMode\Laravel\Host;
use CodeMode\Laravel\HostOptions;
use CodeMode\Laravel\RunnerManager;
use CodeMode\Laravel\Tests\Fixtures\ClosureBridge;
use CodeMode\Laravel\Tests\Fixtures\FakeManifest;
use CodeMode\Laravel\Tests\Fixtures\ThrowingFactory;
use CodeMode\Laravel\Tests\Fixtures\ThrowingRunner;
use CodeMode\RunnerFault;
use CodeMode\ToolDefinition;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;

const MISCONFIGURED_ROW = '{"ok":false,"error":{"type":"unavailable","reason":"misconfigured","message":"The code runner is not set up correctly on this server."},"toolCalls":0}';

/**
 * A bridge whose tools() throws on the given read.
 */
function flakyBridge(int $throwOnRead): HostBridge
{
    return new class($throwOnRead) extends HostBridge
    {
        public int $reads = 0;

        public function __construct(private int $throwOnRead) {}

        protected function tools(): array
        {
            if (++$this->reads === $this->throwOnRead) {
                throw new RuntimeException('/srv/secret');
            }

            return [new ToolDefinition('t')];
        }

        protected function invoke(string $name, array $arguments): mixed
        {
            return 1;
        }
    };
}

// F03: a Throwable from the tool list is a host fault, and tools() is read once per run.

it('reads tools() once per run, so a list that changes later does not reach execute()', function () {
    $bridge = flakyBridge(2);

    $answer = app(Host::class)->execute('return await tools.t()', $bridge);

    expect($answer->text)->toBe('{"ok":true,"result":1,"logs":[],"toolCalls":1}')
        ->and($bridge->reads)->toBe(1);
});

it('gives a host row and reports a Throwable from tools()', function () {
    Exceptions::fake();
    Event::fake([ProgramExecuted::class, RunnerFailed::class]);

    $answer = app(Host::class)->execute('return await tools.t()', flakyBridge(1), HostOptions::ai());

    expect($answer->text)->toBe('{"ok":false,"error":{"type":"host","message":"'.Envelope::HOST_TOOLS_MESSAGE.'"},"toolCalls":0}')
        ->and($answer->kind)->toBe(Answer::HOST);
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === '/srv/secret');
    Event::assertNotDispatched(RunnerFailed::class);
});

it('names the tool of the call when tools() throws during a call', function () {
    $bridge = flakyBridge(1);

    expect(fn () => $bridge->call('t', []))->toThrow(RuntimeException::class, '/srv/secret')
        ->and($bridge->faultTool())->toBe('t')
        ->and($bridge->fault()?->getMessage())->toBe('/srv/secret');
});

// F04: a Throwable from a factory, an extend closure or run() does not leave execute().

it('gives misconfigured for a factory whose make() throws another exception, and reports the cause', function () {
    Exceptions::fake();
    Event::fake([RunnerFailed::class]);
    app(RunnerManager::class)->useDrivers(new DriverRegistry(new FakeManifest(['acme/runner' => ['codemode-runners' => ['acme' => ThrowingFactory::class]]]), DriverRegistry::FIXED));
    config()->set('codemode.default', 'acme');

    $answer = app(Host::class)->execute('return 1', new ClosureBridge);

    expect($answer->text)->toBe(MISCONFIGURED_ROW);
    Exceptions::assertReported(fn (RunnerUnavailable $e) => $e->reason === RunnerFault::Misconfigured && $e->getPrevious() instanceof RuntimeException && str_contains($e->getMessage(), ThrowingFactory::class));
    Event::assertDispatched(RunnerFailed::class, fn (RunnerFailed $e) => $e->runner === 'acme' && $e->reason === RunnerFault::Misconfigured);
});

it('gives misconfigured for an extend closure that throws or returns no CodeRunner', function () {
    Exceptions::fake();
    Runner::extend('weird', fn () => new stdClass);
    Runner::extend('broken', fn () => throw new LogicException('token=sk-1'));

    config()->set('codemode.default', 'weird');
    expect(app(Host::class)->execute('return 1', new ClosureBridge)->text)->toBe(MISCONFIGURED_ROW);

    config()->set('codemode.default', 'broken');
    expect(app(Host::class)->execute('return 1', new ClosureBridge)->text)->toBe(MISCONFIGURED_ROW);

    Exceptions::assertReported(fn (RunnerUnavailable $e) => str_contains($e->getMessage(), "Runner::extend('weird') returned stdClass"));
    Exceptions::assertReported(fn (RunnerUnavailable $e) => $e->getPrevious() instanceof LogicException);
});

it('gives lost for a Throwable from run() that is not a fault of rule 4.8, with the calls that ran', function () {
    Exceptions::fake();
    Event::fake([RunnerFailed::class, ProgramExecuted::class]);
    Runner::extend('buggy', fn () => new ThrowingRunner(new RuntimeException('connect tcp://10.0.0.5:8787 Authorization: Bearer sk-123'), ['t']));
    config()->set('codemode.default', 'buggy');

    $answer = app(Host::class)->execute('return 1', new ClosureBridge(['t' => [['type' => 'object'], fn () => 1]]), HostOptions::mcp());

    expect($answer->text)->toBe('{"ok":false,"error":{"type":"unavailable","reason":"lost","message":"The code runner stopped during the program. Use execute_tools."},"toolCalls":1}')
        ->and($answer->fault)->toBe(RunnerFault::Lost);
    Exceptions::assertReported(fn (RunnerUnavailable $e) => $e->reason === RunnerFault::Lost && $e->toolCalls === 1 && $e->getPrevious() instanceof RuntimeException);
    Event::assertDispatched(RunnerFailed::class, fn (RunnerFailed $e) => $e->runner === 'buggy' && $e->reason === RunnerFault::Lost);
    Event::assertNotDispatched(ProgramExecuted::class);
});

// F08: a Throwable that the bridge threw is a host fault, whatever its class.

it('gives a host row, not a runner fault, for a RunnerUnavailable that a host tool throws', function () {
    Exceptions::fake();
    Event::fake([RunnerFailed::class]);
    $bridge = new ClosureBridge(['agent' => [['type' => 'object'], fn () => throw new RunnerUnavailable('cloudflare', RunnerFault::Auth, 'token sk-1')]]);

    $answer = app(Host::class)->execute('return await tools.agent()', $bridge);

    expect($answer->text)->toBe('{"ok":false,"error":{"type":"host","message":"The server failed while it ran tools.agent."},"toolCalls":1}')
        ->and($answer->kind)->toBe(Answer::HOST);
    Exceptions::assertReported(fn (RunnerUnavailable $e) => $e->runner === 'cloudflare');
    Event::assertNotDispatched(RunnerFailed::class);
});

it('gives the host row when a runner throws another Throwable after a host fault', function () {
    $bridge = new ClosureBridge(['h' => [['type' => 'object'], fn () => throw new Error('boom')]]);
    Runner::extend('wrapping', fn () => new class implements CodeMode\Contracts\CodeRunner
    {
        public function run(string $source, CodeMode\Contracts\ToolBridge $bridge, ?CodeMode\Limits $limits = null, ?CodeMode\RunInputs $inputs = null, mixed $input = null): CodeMode\RunResult
        {
            try {
                $bridge->call('h', []);
            } catch (Throwable $e) {
                throw new RunnerUnavailable('wrapping', RunnerFault::Lost, 'wrapped', 1, $e);
            }

            return CodeMode\RunResult::success('1', new CodeMode\RunInputs(1, 1));
        }
    });
    config()->set('codemode.default', 'wrapping');

    expect(app(Host::class)->execute('x', $bridge)->kind)->toBe(Answer::HOST);
});

// F09: one bridge object serves one run.

it('refuses a bridge that has served a run', function () {
    $bridge = new ClosureBridge(['h' => [['type' => 'object'], fn () => throw new Error('boom')]]);

    expect(app(Host::class)->execute('await tools.h(); return 1', $bridge)->kind)->toBe(Answer::HOST)
        ->and(fn () => app(Host::class)->execute('return 2', $bridge))->toThrow(LogicException::class, 'has served a run');

    expect(app(Host::class)->execute('return 2', new ClosureBridge)->text)->toBe('{"ok":true,"result":2,"logs":[],"toolCalls":0}');
});

it('does not mark a bridge as used when code mode is off', function () {
    config()->set('codemode.enabled', false);
    $bridge = new ClosureBridge;

    expect(app(Host::class)->execute('return 1', $bridge)->kind)->toBe(Answer::OFF);

    config()->set('codemode.enabled', true);

    expect(app(Host::class)->execute('return 1', $bridge)->kind)->toBe(Answer::OK);
});

// F10: execute() needs no catch-all in a host package.

it('reports a Throwable from a ProgramExecuted or RunnerFailed listener and keeps the answer', function () {
    Exceptions::fake();
    Event::listen(ProgramExecuted::class, fn () => throw new RuntimeException('listener /var/secret'));

    expect(app(Host::class)->execute('return 1', new ClosureBridge)->text)->toBe('{"ok":true,"result":1,"logs":[],"toolCalls":0}');

    Event::listen(RunnerFailed::class, fn () => throw new RuntimeException('listener 2'));
    config()->set('codemode.default', 'nothing_declares_this');

    expect(app(Host::class)->execute('return 1', new ClosureBridge)->kind)->toBe(Answer::UNAVAILABLE);
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'listener /var/secret');
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'listener 2');
});

it('takes the bridge for the description, so the description and the run have the same tools', function () {
    $bridge = new ClosureBridge(['get_order' => [['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]], fn () => 1]]);

    $description = app(Host::class)->description($bridge, HostOptions::ai());

    expect($description)->toBe(app(Host::class)->description($bridge->definitions(), HostOptions::ai()))
        ->and($description)->toContain('get_order(');
});

it('does not throw a ToolCallFailed of a tool from execute()', function () {
    $bridge = new ClosureBridge(['f' => [['type' => 'object'], fn () => throw new ToolCallFailed('Order 9 not found.')]]);

    expect(json_decode(app(Host::class)->execute('return await tools.f()', $bridge)->text, true)['error'])->toMatchArray(['type' => 'tool', 'message' => 'Order 9 not found.']);
});
