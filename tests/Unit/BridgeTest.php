<?php

declare(strict_types=1);

use CodeMode\Exceptions\RunAborted;
use CodeMode\Exceptions\ToolCallFailed;
use CodeMode\Json;
use CodeMode\Laravel\Bridge\HostBridge;
use CodeMode\Laravel\Bridge\SchemaCheck;
use CodeMode\Laravel\Bridge\ToolCall;
use CodeMode\Laravel\Events\ProgramExecuted;
use CodeMode\Laravel\Host;
use CodeMode\Laravel\Tests\Fixtures\ClosureBridge;
use Illuminate\Support\Facades\Event;

const ORDER_SCHEMA = [
    'type' => 'object',
    'properties' => [
        'id' => ['type' => 'integer'],
        'note' => ['type' => 'string'],
        'tag' => ['type' => ['string', 'null']],
        'filters' => ['type' => 'object'],
    ],
    'required' => ['id'],
    'additionalProperties' => false,
];

function orderBridge(?Closure $approval = null): ClosureBridge
{
    return new ClosureBridge(['get_order' => [ORDER_SCHEMA, fn (array $a) => $a]], $approval);
}

/**
 * @return array{0: Throwable|null, 1: mixed}
 */
function callBridge(HostBridge $bridge, string $name, string $json): array
{
    try {
        return [null, $bridge->call($name, Json::decodeArguments($json))];
    } catch (Throwable $e) {
        return [$e, null];
    }
}

it('refuses a name that is not in definitions() and does not run it', function () {
    $bridge = orderBridge();

    [$e] = callBridge($bridge, 'delete_all', '{}');

    expect($e)->toBeInstanceOf(ToolCallFailed::class)
        ->and($e->getMessage())->toBe('tools.delete_all is not a tool of this run. Call only the tools of the execute_code description.')
        ->and($bridge->ran)->toBe([])
        ->and($bridge->calls()[0]->status)->toBe(ToolCall::REFUSED);
});

it('checks the arguments with JSON types: "7" is not an integer', function () {
    $bridge = orderBridge();

    [$e] = callBridge($bridge, 'get_order', '{"id":"7"}');

    expect($e)->toBeInstanceOf(ToolCallFailed::class)
        ->and($e->getMessage())->toBe('tools.get_order did not run: its arguments do not match its schema. The field id must be an integer, got a string.')
        ->and($bridge->ran)->toBe([]);
});

it('accepts 7 and 7.0 as an integer', function () {
    $bridge = orderBridge();

    expect(callBridge($bridge, 'get_order', '{"id":7}')[1])->toBe(['id' => 7])
        ->and(callBridge($bridge, 'get_order', '{"id":7.0}')[0])->toBeNull();
});

it('refuses a key that the schema forbids, and a missing required key', function () {
    [$e] = callBridge(orderBridge(), 'get_order', '{"note":"x","extra":1}');

    expect($e->getMessage())->toBe('tools.get_order did not run: its arguments do not match its schema. The field id is required. The field extra is not allowed. Allowed keys: id, note, tag, filters.');
});

it('tells {} and [] apart', function () {
    expect(callBridge(orderBridge(), 'get_order', '{"id":1,"filters":{}}')[0])->toBeNull();

    [$e] = callBridge(orderBridge(), 'get_order', '{"id":1,"filters":[]}');

    expect($e->getMessage())->toContain('The field filters must be an object, got an array.');
});

it('names at most 5 fields', function () {
    $schema = ['type' => 'object', 'properties' => array_fill_keys(['a', 'b', 'c', 'd', 'e', 'f', 'g'], ['type' => 'integer'])];
    $bridge = new ClosureBridge(['t' => [$schema, fn () => 1]]);

    [$e] = callBridge($bridge, 't', '{"a":"1","b":"1","c":"1","d":"1","e":"1","f":"1","g":"1"}');

    expect(substr_count($e->getMessage(), 'The field '))->toBe(5)
        ->and($e->getMessage())->not->toContain('The field f ');
});

it('runs the approval check after the schema check, with the real arguments, and refuses a call that needs approval', function () {
    $bridge = orderBridge(fn (string $name, array $arguments) => $arguments['id'] > 100);

    [$bad] = callBridge($bridge, 'get_order', '{"id":"x"}');
    expect($bad->getMessage())->toContain('do not match')
        ->and($bridge->approvalChecks)->toBe([]);

    [$none, $value] = callBridge($bridge, 'get_order', '{"id":5,"filters":{}}');
    expect($none)->toBeNull()
        ->and($bridge->approvalChecks)->toBe([['get_order', ['id' => 5, 'filters' => []]]]);

    [$needs] = callBridge($bridge, 'get_order', '{"id":500}');
    expect($needs)->toBeInstanceOf(ToolCallFailed::class)
        ->and($needs->getMessage())->toBe('tools.get_order needs approval. Call it directly, not from a program.')
        ->and($bridge->ran)->toHaveCount(1);
});

it('changes each stdClass to an array before the tool sees the arguments', function () {
    $bridge = new ClosureBridge(['t' => [['type' => 'object'], fn (array $a) => $a]]);

    callBridge($bridge, 't', '{"a":{},"b":{"0":"x","1":"y"},"c":[{}],"d":{"e":{}}}');

    expect($bridge->ran[0][1])->toBe(['a' => [], 'b' => ['x', 'y'], 'c' => [[]], 'd' => ['e' => []]]);
});

it('refuses null for an optional field by default, and records it for the hint', function () {
    $bridge = orderBridge();

    [$e] = callBridge($bridge, 'get_order', '{"id":1,"note":null}');

    expect($e->getMessage())->toContain('The field note must be a string, got null.')
        ->and($bridge->calls()[0]->nullForOptional)->toBeTrue()
        ->and($bridge->droppedNulls())->toBe([]);
});

it('drops null for an optional field whose schema does not allow null with null_as_absent', function () {
    $bridge = orderBridge()->useNullAsAbsent(true);

    [$e, $value] = callBridge($bridge, 'get_order', '{"id":1,"note":null,"tag":null}');

    expect($e)->toBeNull()
        ->and($value)->toBe(['id' => 1, 'tag' => null])
        ->and($bridge->droppedNulls())->toBe(['get_order.note']);

    [$required] = callBridge($bridge, 'get_order', '{"id":null}');

    expect($required->getMessage())->toContain('The field id must be an integer, got null.');
});

it('records null_as_absent drops in ProgramExecuted', function () {
    config()->set('codemode.fixes.null_as_absent', true);
    Event::fake([ProgramExecuted::class]);

    $answer = app(Host::class)->execute('return await tools.get_order({ id: 1, note: null })', orderBridge());

    expect($answer->result->json)->toBe('{"id":1}');
    Event::assertDispatched(ProgramExecuted::class, fn (ProgramExecuted $e) => $e->droppedNulls === ['get_order.note']);
});

it('keeps the schema error by default for null in an optional field, with the null hint', function () {
    $answer = app(Host::class)->execute('return await tools.get_order({ id: 1, note: null })', orderBridge());

    expect($answer->result->error->type->value)->toBe('tool')
        ->and($answer->text)->toContain('Leave out an optional argument instead of passing null.');
});

it('passes ToolCallFailed and RunAborted from the tool through, and records a host fault for any other Throwable', function () {
    $bridge = new ClosureBridge([
        'fail' => [['type' => 'object'], fn () => throw new ToolCallFailed('Order 9 not found.')],
        'stop' => [['type' => 'object'], fn () => throw new RunAborted],
        'boom' => [['type' => 'object'], fn () => throw new LogicException('x')],
        'nan' => [['type' => 'object'], fn () => NAN],
    ]);

    expect(callBridge($bridge, 'fail', '{}')[0])->toBeInstanceOf(ToolCallFailed::class)
        ->and($bridge->fault())->toBeNull()
        ->and(callBridge($bridge, 'stop', '{}')[0])->toBeInstanceOf(RunAborted::class)
        ->and($bridge->aborted())->toBeInstanceOf(RunAborted::class)
        ->and($bridge->fault())->toBeNull();

    [$boom] = callBridge($bridge, 'boom', '{}');

    expect($boom)->toBeInstanceOf(LogicException::class)
        ->and($bridge->fault())->toBe($boom)
        ->and($bridge->faultTool())->toBe('boom')
        ->and(array_map(fn (ToolCall $c) => $c->status, $bridge->calls()))->toBe([ToolCall::FAILED, ToolCall::STOPPED, ToolCall::STOPPED]);
});

it('records a host fault for a value that is not JSON data', function () {
    $bridge = new ClosureBridge(['nan' => [['type' => 'object'], fn () => NAN]]);

    [$e] = callBridge($bridge, 'nan', '{}');

    expect($e)->toBeInstanceOf(InvalidArgumentException::class)
        ->and($bridge->faultTool())->toBe('nan');
});

it('gives the host envelope for a value that is not JSON data on the interpreter runner', function () {
    $bridge = new ClosureBridge(['obj' => [['type' => 'object'], fn () => new ArrayObject([1])]]);

    $answer = app(Host::class)->execute('try { await tools.obj({}) } catch { return "caught" } return 1', $bridge);

    expect($answer->text)->toBe('{"ok":false,"error":{"type":"host","message":"The server failed while it ran tools.obj."},"toolCalls":1}');
});

it('counts a refused call in toolCalls', function () {
    $answer = app(Host::class)->execute('try { await tools.get_order({ id: "7" }) } catch (e) { return e.message }', orderBridge());

    expect($answer->result->toolCalls)->toBe(1)
        ->and($answer->result->value)->toBe('tools.get_order did not run: its arguments do not match its schema. The field id must be an integer, got a string.');
});

it('has the core tool names: hidden tools are a TypeError and never reach the bridge', function () {
    $bridge = orderBridge();

    $answer = app(Host::class)->execute('try { await tools.delete_all({}) } catch (e) { return e.name }', $bridge);

    expect($answer->result->json)->toBe('"TypeError"')
        ->and($bridge->calls())->toBe([]);
});

it('knows which schemas allow null', function () {
    expect(SchemaCheck::allowsNull(['type' => 'string']))->toBeFalse()
        ->and(SchemaCheck::allowsNull(['type' => ['string', 'null']]))->toBeTrue()
        ->and(SchemaCheck::allowsNull(['type' => 'string', 'nullable' => true]))->toBeTrue()
        ->and(SchemaCheck::allowsNull(['anyOf' => [['type' => 'string'], ['type' => 'null']]]))->toBeTrue()
        ->and(SchemaCheck::allowsNull(['enum' => ['a', 'b']]))->toBeFalse()
        ->and(SchemaCheck::allowsNull(['description' => 'any']))->toBeTrue();
});

it('checks enum, const, ranges, lengths, patterns and items', function () {
    $schema = [
        'type' => 'object',
        'properties' => [
            'status' => ['type' => 'string', 'enum' => ['open', 'closed']],
            'n' => ['type' => 'number', 'minimum' => 1, 'maximum' => 5],
            'code' => ['type' => 'string', 'pattern' => '^[A-Z]{3}$', 'maxLength' => 3],
            'ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'maxItems' => 2],
            'v' => ['const' => 1],
        ],
    ];
    $check = new SchemaCheck;

    expect($check->errors($schema, Json::decodeArguments('{"status":"open","n":5,"code":"ABC","ids":[1,2],"v":1.0}')))->toBe([])
        ->and($check->errors($schema, Json::decodeArguments('{"status":"x","n":6,"code":"abcd","ids":[1,"2",3],"v":2}')))->toBe([
            'The field status must be one of: "open", "closed".',
            'The field n must be at most 5.',
            'The field code must have at most 3 characters.',
            'The field code must match the pattern ^[A-Z]{3}$.',
            'The field ids must have at most 2 items.',
        ]);
});
