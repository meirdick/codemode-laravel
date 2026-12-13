<?php

declare(strict_types=1);

use CodeMode\Contracts\ToolBridge;
use CodeMode\ErrorType;
use CodeMode\Laravel\Answer;
use CodeMode\Laravel\Bridge\HostBridge;
use CodeMode\Laravel\Description;
use CodeMode\Laravel\Events\ProgramExecuted;
use CodeMode\Laravel\Facades\Runner;
use CodeMode\Laravel\Hints;
use CodeMode\Laravel\Host;
use CodeMode\Laravel\HostOptions;
use CodeMode\Laravel\Tests\Fixtures\ClosureBridge;
use CodeMode\RunError;
use CodeMode\RunInputs;
use CodeMode\RunResult;
use CodeMode\Tools\ToolNames;
use CodeMode\Tools\ToolResult;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;

// Reports of the host package builds against codemode/laravel.

it('keeps description() working when tools() throws, and reports why', function () {
    Exceptions::fake();

    $bridge = new class extends HostBridge
    {
        protected function tools(): array
        {
            throw new InvalidArgumentException('Duplicate tool name [ping] in ToolSearch catalog.');
        }

        protected function invoke(string $name, array $arguments): mixed
        {
            return null;
        }
    };

    $text = app(Host::class)->description($bridge, HostOptions::mcp());

    expect($text)->toBe(app(Host::class)->description([], HostOptions::mcp()))
        ->and($text)->toContain('Run a JavaScript program');
    Exceptions::assertReported(fn (InvalidArgumentException $e): bool => $e->getMessage() === 'Duplicate tool name [ping] in ToolSearch catalog.');
});

it('gives the host row at the run of a bridge whose tools() threw for the description', function () {
    Exceptions::fake();

    $bridge = new class extends HostBridge
    {
        protected function tools(): array
        {
            throw new RuntimeException('no list');
        }

        protected function invoke(string $name, array $arguments): mixed
        {
            return null;
        }
    };

    app(Host::class)->description($bridge, HostOptions::mcp());
    $answer = app(Host::class)->execute('return 1', $bridge, HostOptions::mcp());

    expect($answer->kind)->toBe(Answer::HOST)
        ->and($answer->text)->toBe('{"ok":false,"error":{"type":"host","message":"The server failed while it listed the tools."},"toolCalls":0}');
});

it('reads a throwing tool list once and reports it once for the description and the run', function () {
    $reports = 0;
    app(ExceptionHandler::class)->reportable(function (RuntimeException $e) use (&$reports): bool {
        $reports += $e->getMessage() === 'no list' ? 1 : 0;

        return false;
    });

    $bridge = new class extends HostBridge
    {
        public int $reads = 0;

        protected function tools(): array
        {
            $this->reads++;

            throw new RuntimeException('no list');
        }

        protected function invoke(string $name, array $arguments): mixed
        {
            return null;
        }
    };

    app(Host::class)->description($bridge, HostOptions::mcp());
    $answer = app(Host::class)->execute('return 1', $bridge, HostOptions::mcp());

    expect($answer->kind)->toBe(Answer::HOST)
        ->and($bridge->reads)->toBe(1)
        ->and($reports)->toBe(1);
});

it('cuts each key of the shape hint to 40 bytes', function () {
    $keys = [];

    foreach (range(1, 20) as $i) {
        $keys[sprintf('%02d', $i).str_repeat('k', 4998)] = $i;
    }

    $bridge = new ClosureBridge(['big' => [['type' => 'object'], fn () => $keys]]);

    $answer = app(Host::class)->execute('const r = await tools.big(); return r.x.y;', $bridge);
    $message = json_decode($answer->text)->error->message;

    expect(strlen($answer->text))->toBeLessThan(5000)
        ->and(strlen($message))->toBeLessThanOrEqual(4096)
        ->and($message)->toContain('The last tool result (tools.big) was an object with keys 01'.str_repeat('k', 35).'..., 02')
        ->and($message)->not->toContain(str_repeat('k', 38));
});

it('cuts a key on a UTF-8 character boundary', function () {
    expect(Hints::describe([str_repeat('é', 30) => 1]))->toBe('an object with keys '.str_repeat('é', 18).'...');
});

it('leaves out a hint that does not fit in full in 4096 bytes', function (int $bytes, bool $shape, bool $ran) {
    // The shape hint is 95 bytes with its space, the calls-that-ran hint 69.
    // The message does not end with a period, so the first hint that fits
    // adds 1 byte more: the period (rule 14.27).
    $message = "TypeError: Cannot read properties of undefined (reading 'y')";
    $message .= str_repeat('x', $bytes - strlen($message));
    Runner::fake(function (string $source, ToolBridge $bridge) use ($message): RunResult {
        $bridge->call('big', []);

        return RunResult::failure(new RunError(ErrorType::Runtime, $message), new RunInputs(1, 1), toolCalls: 1);
    });

    $bridge = new ClosureBridge(['big' => [['type' => 'object'], fn () => [str_repeat('é', 18) => 1]]]);
    $text = json_decode(app(Host::class)->execute('const r = await tools.big(); return r.x.y;', $bridge)->text)->error->message;
    $shapeHint = ' The last tool result (tools.big) was an object with keys '.str_repeat('é', 18).'.';
    $ranHint = ' These tool calls ran: big (1). Do not repeat calls that change data.';

    expect(strlen($shapeHint))->toBe(95)
        ->and(strlen($ranHint))->toBe(69)
        ->and($text)->toBe($message.($shape || $ran ? '.' : '').($shape ? $shapeHint : '').($ran ? $ranHint : ''))
        ->and(strlen($text))->toBeLessThanOrEqual(4096);
})->with([
    'both fit' => [3931, true, true],
    'the first fits to the last byte' => [4000, true, false],
    'only the second fits' => [4020, false, true],
    'the second fits to the last byte' => [4026, false, true],
    'none fits' => [4027, false, false],
]);

it('cuts a runner message of more than 4096 bytes on a UTF-8 character boundary and adds no hint', function () {
    $message = 'Error: '.str_repeat('é', 2100);
    Runner::fake(fn (): RunResult => RunResult::failure(new RunError(ErrorType::Runtime, $message), new RunInputs(1, 1)));

    $text = json_decode(app(Host::class)->execute('return 1', new ClosureBridge([]))->text)->error->message;

    expect(strlen($text))->toBe(4095)
        ->and(mb_check_encoding($text, 'UTF-8'))->toBeTrue()
        ->and($text)->toBe(substr($message, 0, 4095));
});

it('gives a syntax program error and runs nothing when the code is missing or is not a string', function (mixed $code) {
    Event::fake([ProgramExecuted::class]);
    $fake = Runner::fake(1);

    $answer = app(Host::class)->execute($code, new ClosureBridge);

    expect($answer->text)->toBe('{"ok":false,"error":{"type":"syntax","message":"'.Host::MISSING_CODE.'","line":null},"logs":[],"toolCalls":0}')
        ->and($answer->isError)->toBeTrue()
        ->and($answer->kind)->toBe(Answer::PROGRAM_ERROR);
    $fake->assertNothingRan();
    Event::assertNotDispatched(ProgramExecuted::class);
})->with([[null], [42], [['return 1']]]);

it('names the collision suffix in the name rule', function () {
    $names = new ToolNames(['get-order', 'get_order']);

    expect($names->programName('get-order'))->toBe('get_order_2')
        ->and(Description::NAME_RULE)->toContain('_2, _3');
});

it('gives limit for a tool text of JSON deeper than PHP can decode', function (int $levels) {
    $text = str_repeat('[', $levels).str_repeat(']', $levels);
    $bridge = new ClosureBridge(['deep' => [['type' => 'object'], fn () => ToolResult::fromText($text)]]);

    $answer = json_decode(app(Host::class)->execute('const v = await tools.deep(); return typeof v;', $bridge)->text);

    expect($answer->ok)->toBeFalse()
        ->and($answer->error->type)->toBe('limit')
        ->and($answer->toolCalls)->toBe(1);
})->with([501, 512, 513, 600, 100000]);
