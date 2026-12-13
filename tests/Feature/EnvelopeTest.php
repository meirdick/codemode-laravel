<?php

declare(strict_types=1);

use CodeMode\ErrorType;
use CodeMode\Exceptions\RunAborted;
use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Laravel\Answer;
use CodeMode\Laravel\Envelope;
use CodeMode\Laravel\Facades\Runner;
use CodeMode\Laravel\FaultText;
use CodeMode\Laravel\Host;
use CodeMode\Laravel\HostOptions;
use CodeMode\Laravel\Tests\Fixtures\ClosureBridge;
use CodeMode\RunError;
use CodeMode\RunInputs;
use CodeMode\RunnerFault;
use CodeMode\RunResult;
use Illuminate\Support\Facades\Exceptions;

function inputs(): RunInputs
{
    return new RunInputs(1765411200000, 7);
}

function echoBridge(): ClosureBridge
{
    return new ClosureBridge([
        'echo' => [['type' => 'object'], fn (array $a) => $a],
        'boom' => [['type' => 'object'], fn () => throw new LogicException('database is down at /var/www/app.php')],
    ]);
}

it('inserts RunResult::$json as it is: slash, non-ASCII text, 1.0 and an integer above 2^53', function () {
    $json = '{"url":"https://example.com/a/b","name":"Zoë 😀 é","price":1.0,"big":12345678901234567890,"n":[9007199254740993,-0.0]}';
    Runner::fake(RunResult::success($json, inputs(), logs: ['a/b é', 'x'], toolCalls: 3));

    $answer = app(Host::class)->execute('return 1', echoBridge());

    expect($answer->text)->toBe('{"ok":true,"result":'.$json.',"logs":["a/b é","x"],"toolCalls":3}')
        ->and($answer->isError)->toBeFalse()
        ->and($answer->kind)->toBe(Answer::OK);
});

it('adds the no-value note, also with hints false', function (bool $hints) {
    config()->set('codemode.hints', $hints);
    Runner::fake(RunResult::success('null', inputs(), noValue: true));

    $answer = app(Host::class)->execute('const x = 1; x', echoBridge());

    expect($answer->text)->toBe('{"ok":true,"result":null,"logs":[],"toolCalls":0,"note":"The program returned no value. End it with return <answer>."}');
})->with([true, false]);

it('has no note for an explicit null', function () {
    Runner::fake(RunResult::success('null', inputs()));

    expect(app(Host::class)->execute('return null', echoBridge())->text)->toBe('{"ok":true,"result":null,"logs":[],"toolCalls":0}');
});

it('gives the program error row with type, message, line, logs and toolCalls', function () {
    config()->set('codemode.hints', false);
    Runner::fake(RunResult::failure(new RunError(ErrorType::Runtime, 'TypeError: x/y "é"', 4, 2), inputs(), ['a'], 2));

    $answer = app(Host::class)->execute('return 1', echoBridge());

    expect($answer->text)->toBe('{"ok":false,"error":{"type":"runtime","message":"TypeError: x/y \"é\"","line":4},"logs":["a"],"toolCalls":2}')
        ->and($answer->isError)->toBeTrue()
        ->and($answer->kind)->toBe(Answer::PROGRAM_ERROR);
});

it('gives line null when the runner has no line', function () {
    config()->set('codemode.hints', false);
    Runner::fake(RunResult::failure(new RunError(ErrorType::Limit, 'Tool call limit exceeded: a run can make at most 3 tool calls.'), inputs(), [], 3));

    expect(app(Host::class)->execute('return 1', echoBridge())->text)
        ->toBe('{"ok":false,"error":{"type":"limit","message":"Tool call limit exceeded: a run can make at most 3 tool calls.","line":null},"logs":[],"toolCalls":3}');
});

dataset('faults', [
    'not_installed' => [RunnerFault::NotInstalled, 'The code runner is not installed on this server.'],
    'misconfigured' => [RunnerFault::Misconfigured, 'The code runner is not set up correctly on this server.'],
    'unreachable' => [RunnerFault::Unreachable, 'The code runner cannot be reached.'],
    'auth' => [RunnerFault::Auth, "The code runner refused this server's credentials."],
    'capacity' => [RunnerFault::Capacity, 'The code runner is over capacity. Try again later.'],
    'lost' => [RunnerFault::Lost, 'The code runner stopped during the program.'],
]);

it('gives the runner fault row with the fixed text, without execute_tools', function (RunnerFault $reason, string $text) {
    Exceptions::fake();
    $secret = 'https://codemode-loader.secret.workers.dev token=abcdef /home/app/vendor/x.php #0';
    $fault = new RunnerUnavailable('cloudflare', $reason, $secret, 2, new RuntimeException('cause '.$secret));
    Runner::fake(fn () => throw $fault);

    $answer = app(Host::class)->execute('return 1', echoBridge(), HostOptions::ai());

    expect($answer->text)->toBe('{"ok":false,"error":{"type":"unavailable","reason":"'.$reason->value.'","message":'.json_encode($text, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).'},"toolCalls":2}')
        ->and($answer->text)->not->toContain('secret')->not->toContain('/home')->not->toContain('#0')->not->toContain('token')
        ->and($answer->kind)->toBe(Answer::UNAVAILABLE)
        ->and($answer->fault)->toBe($reason)
        ->and(FaultText::for($reason))->toBe($text);

    Exceptions::assertReported(fn (RunnerUnavailable $e) => $e === $fault && $e->getPrevious() instanceof RuntimeException);
})->with('faults');

it('gives the runner fault row with " Use execute_tools." when execute_tools is listed', function (RunnerFault $reason, string $text) {
    Exceptions::fake();
    Runner::fake(fn () => throw new RunnerUnavailable('process', $reason));

    $answer = app(Host::class)->execute('return 1', echoBridge(), HostOptions::mcp());

    expect($answer->text)->toBe('{"ok":false,"error":{"type":"unavailable","reason":"'.$reason->value.'","message":'.json_encode($text.' Use execute_tools.', JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).'},"toolCalls":0}')
        ->and(FaultText::for($reason, true))->toBe($text.' Use execute_tools.');
})->with('faults');

it('gives the host fault row and reports the Throwable', function () {
    Exceptions::fake();
    Runner::fake(function (string $source, $bridge) {
        $bridge->call('echo', ['a' => 1]);
        $bridge->call('boom', []);
    });

    $answer = app(Host::class)->execute('return 1', echoBridge());

    expect($answer->text)->toBe('{"ok":false,"error":{"type":"host","message":"The server failed while it ran tools.boom."},"toolCalls":2}')
        ->and($answer->kind)->toBe(Answer::HOST)
        ->and($answer->text)->not->toContain('/var/www');

    Exceptions::assertReported(LogicException::class);
});

it('gives the host fault row with the interpreter runner', function () {
    Exceptions::fake();

    $answer = app(Host::class)->execute('await tools.echo({}); try { await tools.boom({}) } catch (e) { return "caught" } return 1', echoBridge());

    expect($answer->text)->toBe('{"ok":false,"error":{"type":"host","message":"The server failed while it ran tools.boom."},"toolCalls":2}');
    Exceptions::assertReported(LogicException::class);
});

it('gives the aborted row and does not report', function () {
    Exceptions::fake();
    $bridge = new ClosureBridge([
        'echo' => [['type' => 'object'], fn (array $a) => $a],
        'stop' => [['type' => 'object'], fn () => throw new RunAborted],
    ]);

    $answer = app(Host::class)->execute('await tools.echo({}); await tools.stop({}); await tools.echo({}); return 1', $bridge);

    expect($answer->text)->toBe('{"ok":false,"error":{"type":"aborted","message":"The run was stopped."},"toolCalls":2}')
        ->and($answer->kind)->toBe(Answer::ABORTED)
        ->and($bridge->ran)->toHaveCount(2);

    Exceptions::assertNothingReported();
});

it('builds each row with the Envelope helpers', function () {
    expect(Envelope::aborted(0))->toBe('{"ok":false,"error":{"type":"aborted","message":"The run was stopped."},"toolCalls":0}')
        ->and(Envelope::host('get_order', 1))->toBe('{"ok":false,"error":{"type":"host","message":"The server failed while it ran tools.get_order."},"toolCalls":1}')
        ->and(Envelope::unavailable(RunnerFault::Lost, true, 4))->toBe('{"ok":false,"error":{"type":"unavailable","reason":"lost","message":"The code runner stopped during the program. Use execute_tools."},"toolCalls":4}')
        ->and(Envelope::programError('syntax', 'SyntaxError: x', 3, [], 0))->toBe('{"ok":false,"error":{"type":"syntax","message":"SyntaxError: x","line":3},"logs":[],"toolCalls":0}');
});

it('never moves a run to another runner after a fault', function () {
    Exceptions::fake();
    config()->set('codemode.default', 'process');
    config()->set('codemode.runners.process.binary', '/nonexistent/codemode-engine');

    $interpreterBuilt = false;
    Runner::extend('interpreter', function () use (&$interpreterBuilt) {
        $interpreterBuilt = true;

        return new CodeMode\Laravel\Tests\Fixtures\StaticRunner;
    });

    $answer = app(Host::class)->execute('return 1', echoBridge());

    expect($answer->kind)->toBe(Answer::UNAVAILABLE)
        ->and($answer->fault)->toBe(RunnerFault::NotInstalled)
        ->and($interpreterBuilt)->toBeFalse();
});
