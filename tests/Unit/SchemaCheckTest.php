<?php

declare(strict_types=1);

use CodeMode\Exceptions\ToolCallFailed;
use CodeMode\Laravel\Bridge\SchemaCheck;
use CodeMode\Laravel\Bridge\SchemaNotChecked;
use CodeMode\Laravel\Host;
use CodeMode\Laravel\Tests\Fixtures\ClosureBridge;
use Illuminate\Support\Facades\Exceptions;

/**
 * @param  array<string, mixed>  $schema
 * @param  array<array-key, mixed>  $arguments
 * @return list<string>
 */
function schemaErrors(array $schema, array $arguments): array
{
    return (new SchemaCheck)->errors($schema, $arguments);
}

// F05: $ref, allOf, unevaluatedProperties, anyOf/oneOf next to type or properties (rule 14.19).

it('follows a local $ref: "7" is not an integer', function () {
    $schema = ['type' => 'object', 'properties' => ['n' => ['$ref' => '#/$defs/int']], '$defs' => ['int' => ['type' => 'integer']]];

    expect(schemaErrors($schema, ['n' => '7']))->toBe(['The field n must be an integer, got a string.'])
        ->and(schemaErrors($schema, ['n' => 7]))->toBe([]);

    $draft07 = ['type' => 'object', 'properties' => ['a' => ['$ref' => '#/definitions/addr']], 'definitions' => ['addr' => ['type' => 'object', 'properties' => ['zip' => ['type' => 'string']], 'additionalProperties' => false]]];

    expect(schemaErrors($draft07, ['a' => ['zip' => '1', 'x' => 1]]))->toBe(['The field a.x is not allowed. Allowed keys: zip.']);
});

it('follows a recursive $ref and stops a $ref cycle', function () {
    $tree = ['type' => 'object', 'properties' => ['node' => ['$ref' => '#/$defs/node']], '$defs' => ['node' => ['type' => 'object', 'properties' => ['v' => ['type' => 'integer'], 'next' => ['$ref' => '#/$defs/node']]]]];

    expect(schemaErrors($tree, ['node' => ['v' => 1, 'next' => ['v' => 2, 'next' => ['v' => 'x']]]]))->toBe(['The field node.next.next.v must be an integer, got a string.']);

    $check = new SchemaCheck;

    expect($check->errors(['$ref' => '#', 'type' => 'object'], ['a' => 1]))->toBe([])
        ->and($check->unchecked())->toBe(['$ref $ref (#, a cycle)']);
});

it('checks every branch of allOf', function () {
    $schema = ['type' => 'object', 'allOf' => [['properties' => ['n' => ['type' => 'integer']]], ['required' => ['m']]]];

    expect(schemaErrors($schema, ['n' => '7', 'm' => 1]))->toBe(['The field n must be an integer, got a string.'])
        ->and(schemaErrors($schema, ['n' => 7]))->toBe(['The field m is required.'])
        ->and(schemaErrors($schema, ['n' => 7, 'm' => 1]))->toBe([]);
});

it('refuses a key that unevaluatedProperties false forbids, and counts the keys of allOf, $ref and a matching anyOf', function () {
    $flat = ['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'unevaluatedProperties' => false];

    expect(schemaErrors($flat, ['a' => 'x', 'zz' => 1]))->toBe(['The field zz is not allowed. Allowed keys: a.'])
        ->and(schemaErrors($flat, ['a' => 'x']))->toBe([]);

    $composed = [
        'type' => 'object',
        'allOf' => [['properties' => ['a' => ['type' => 'string']]], ['$ref' => '#/$defs/b']],
        'anyOf' => [['properties' => ['c' => ['type' => 'integer']], 'required' => ['c']], ['properties' => ['d' => true], 'required' => ['d']]],
        'unevaluatedProperties' => false,
        '$defs' => ['b' => ['properties' => ['b' => ['type' => 'string']]]],
    ];

    expect(schemaErrors($composed, ['a' => 'x', 'b' => 'y', 'c' => 1]))->toBe([])
        ->and(schemaErrors($composed, ['a' => 'x', 'c' => 1, 'd' => 2]))->toBe([])
        ->and(schemaErrors($composed, ['c' => 1, 'e' => 1]))->toContain('The field e is not allowed. Allowed keys: none.');

    $schema = ['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'unevaluatedProperties' => ['type' => 'integer']];

    expect(schemaErrors($schema, ['a' => 'x', 'n' => 'y']))->toBe(['The field n must be an integer, got a string.']);
});

it('checks anyOf and oneOf next to type and properties', function () {
    $schema = ['type' => 'object', 'properties' => ['a' => ['type' => 'string'], 'b' => ['type' => 'string']], 'anyOf' => [['required' => ['a']], ['required' => ['b']]]];

    expect(schemaErrors($schema, []))->toBe(['The arguments does not match any of its allowed types.'])
        ->and(schemaErrors($schema, ['b' => 'x']))->toBe([])
        ->and(schemaErrors($schema, ['a' => 1]))->toContain('The field a must be a string, got a number.');

    $one = ['type' => 'object', 'properties' => ['v' => ['type' => 'string', 'oneOf' => [['minLength' => 3], ['maxLength' => 1]]]]];

    expect(schemaErrors($one, ['v' => 'ab']))->toBe(['The field v does not match any of its allowed types.'])
        ->and(schemaErrors($one, ['v' => 'abc']))->toBe([]);
});

// F06: a pattern that PCRE cannot compile, a false sub-schema, oneOf.

it('checks a pattern with an escaped slash, and $ only at the end as in JavaScript', function () {
    $schema = ['type' => 'object', 'properties' => ['p' => ['type' => 'string', 'pattern' => '^a\/b$']]];

    expect(schemaErrors($schema, ['p' => 'zzz']))->toBe(['The field p must match the pattern ^a\/b$.'])
        ->and(schemaErrors($schema, ['p' => 'a/b']))->toBe([])
        ->and(schemaErrors($schema, ['p' => "a/b\n"]))->toBe(['The field p must match the pattern ^a\/b$.']);

    expect(schemaErrors(['properties' => ['p' => ['pattern' => 'a/b']]], ['p' => 'xa/by']))->toBe([])
        ->and(schemaErrors(['properties' => ['p' => ['pattern' => '^\d+$']]], ['p' => '12a']))->toHaveCount(1);
});

it('lists a pattern that PCRE cannot compile as unchecked, and the bridge reports it once per tool', function () {
    $schema = ['type' => 'object', 'properties' => ['p' => ['type' => 'string', 'pattern' => '^\\u0041$']]];
    $check = new SchemaCheck;

    expect($check->errors($schema, ['p' => 'zzz']))->toBe([])
        ->and($check->unchecked())->toBe(['properties.p pattern']);

    Exceptions::fake();
    $bridge = new ClosureBridge(['t' => [$schema, fn (array $a) => $a]]);
    $bridge->call('t', ['p' => 'x']);
    $bridge->call('t', ['p' => 'y']);

    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (SchemaNotChecked $e) => $e->tool === 't' && $e->keywords === ['properties.p pattern']);
});

it('forbids a key whose schema is false and allows one whose schema is true', function () {
    $schema = ['type' => 'object', 'properties' => ['secret' => false, 'any' => true]];

    expect(schemaErrors($schema, ['secret' => 1]))->toBe(['The field secret is not allowed.'])
        ->and(schemaErrors($schema, ['any' => [1, 'x']]))->toBe([])
        ->and(schemaErrors(['type' => 'object', 'additionalProperties' => false, 'properties' => ['a' => true]], ['b' => 1]))->toBe(['The field b is not allowed. Allowed keys: a.']);
});

it('needs exactly one oneOf branch', function () {
    $schema = ['type' => 'object', 'properties' => ['v' => ['oneOf' => [['type' => 'number'], ['type' => 'integer']]]]];

    expect(schemaErrors($schema, ['v' => 3]))->toBe(['The field v matches more than one of its allowed types; it must match exactly one.'])
        ->and(schemaErrors($schema, ['v' => 3.5]))->toBe([])
        ->and(schemaErrors($schema, ['v' => 'x']))->toBe(['The field v does not match any of its allowed types.']);
});

it('checks not, if/then/else, dependencies, property names, key counts, tuples and contains', function () {
    expect(schemaErrors(['properties' => ['s' => ['not' => ['const' => 'root']]]], ['s' => 'root']))->toBe(['The field s has a value that its schema forbids.'])
        ->and(schemaErrors(['if' => ['properties' => ['kind' => ['const' => 'card']], 'required' => ['kind']], 'then' => ['required' => ['number']], 'else' => ['required' => ['iban']]], ['kind' => 'card']))->toBe(['The field number is required.'])
        ->and(schemaErrors(['if' => ['properties' => ['kind' => ['const' => 'card']], 'required' => ['kind']], 'then' => ['required' => ['number']], 'else' => ['required' => ['iban']]], ['kind' => 'bank']))->toBe(['The field iban is required.'])
        ->and(schemaErrors(['dependentRequired' => ['card' => ['cvc']]], ['card' => '1']))->toBe(['The field cvc is required when card is set.'])
        ->and(schemaErrors(['dependencies' => ['card' => ['cvc']]], ['card' => '1']))->toBe(['The field cvc is required when card is set.'])
        ->and(schemaErrors(['dependentSchemas' => ['card' => ['properties' => ['cvc' => ['type' => 'string']]]]], ['card' => 1, 'cvc' => 1]))->toBe(['The field cvc must be a string, got a number.'])
        ->and(schemaErrors(['propertyNames' => ['pattern' => '^[a-z]+$']], ['ok' => 1, 'Bad' => 2]))->toBe(['The field Bad is not an allowed key name.'])
        ->and(schemaErrors(['minProperties' => 1], []))->toBe(['The arguments must have at least 1 keys.'])
        ->and(schemaErrors(['properties' => ['t' => ['prefixItems' => [['type' => 'integer'], ['type' => 'string']], 'items' => false]]], ['t' => [1, 2]]))->toBe(['The field t.1 must be a string, got a number.'])
        ->and(schemaErrors(['properties' => ['t' => ['prefixItems' => [['type' => 'integer']], 'items' => false]]], ['t' => [1, 2]]))->toBe(['The field t.1 is not allowed.'])
        ->and(schemaErrors(['properties' => ['t' => ['items' => [['type' => 'integer']], 'additionalItems' => ['type' => 'string']]]], ['t' => [1, 2]]))->toBe(['The field t.1 must be a string, got a number.'])
        ->and(schemaErrors(['properties' => ['t' => ['contains' => ['type' => 'string']]]], ['t' => [1, 2]]))->toBe(['The field t must have at least 1 item that match its "contains" schema.'])
        ->and(schemaErrors(['patternProperties' => ['^n_' => ['type' => 'integer']], 'additionalProperties' => false], ['n_a' => 'x', 'z' => 1]))->toBe(['The field n_a must be an integer, got a string.', 'The field z is not allowed. Allowed keys: none.']);
});

it('lists a keyword that it cannot check, and a $ref to another document, as unchecked', function () {
    $check = new SchemaCheck;
    $schema = ['type' => 'object', 'properties' => ['a' => ['$ref' => 'https://example.com/a.json'], 'l' => ['type' => 'array', 'unevaluatedItems' => false]]];

    expect($check->errors($schema, ['a' => 1, 'l' => [1]]))->toBe([])
        ->and($check->unchecked())->toBe(['properties.a $ref (https://example.com/a.json)', 'properties.l unevaluatedItems']);

    // Annotations and keys that are not JSON Schema keywords are not reported.
    $check->errors(['type' => 'object', 'title' => 'T', 'properties' => ['e' => ['type' => 'string', 'format' => 'email', 'x-label' => 'E']]], ['e' => 'no']);

    expect($check->unchecked())->toBe([]);
});

it('reads stdClass schemas', function () {
    $schema = ['type' => 'object', 'properties' => (object) ['n' => (object) ['type' => 'integer']], 'required' => ['n']];

    expect(schemaErrors($schema, ['n' => '7']))->toBe(['The field n must be an integer, got a string.']);
});

it('refuses a $ref mismatch before the tool runs, through a real run', function () {
    config()->set('codemode.hints', false);
    $bridge = new ClosureBridge(['t' => [['type' => 'object', 'properties' => ['n' => ['$ref' => '#/$defs/int']], '$defs' => ['int' => ['type' => 'integer']]], fn (array $a) => $a]]);

    $answer = app(Host::class)->execute('try { await tools.t({ n: "7" }); return "ran" } catch (e) { return e.message }', $bridge);

    expect($answer->text)->toBe('{"ok":true,"result":"tools.t did not run: its arguments do not match its schema. The field n must be an integer, got a string.","logs":[],"toolCalls":1}')
        ->and($bridge->ran)->toBe([]);
});

it('allowsNull follows $ref, allOf and anyOf', function () {
    $root = ['$defs' => ['s' => ['type' => 'string'], 'ns' => ['type' => ['string', 'null']]]];

    expect(SchemaCheck::allowsNull(['$ref' => '#/$defs/s'], $root))->toBeFalse()
        ->and(SchemaCheck::allowsNull(['$ref' => '#/$defs/ns'], $root))->toBeTrue()
        ->and(SchemaCheck::allowsNull(['allOf' => [['type' => ['string', 'null']], ['type' => 'string']]]))->toBeFalse()
        ->and(SchemaCheck::allowsNull(['anyOf' => [['type' => 'string'], ['type' => 'null']]]))->toBeTrue()
        ->and(SchemaCheck::allowsNull(false))->toBeFalse()
        ->and(SchemaCheck::allowsNull(['description' => 'x']))->toBeTrue();
});

it('null_as_absent drops a null for an optional $ref field that does not allow null', function () {
    config()->set('codemode.fixes.null_as_absent', true);
    $bridge = new ClosureBridge(['t' => [['type' => 'object', 'properties' => ['n' => ['$ref' => '#/$defs/s']], '$defs' => ['s' => ['type' => 'string']]], fn (array $a) => (object) $a]]);

    expect(app(Host::class)->execute('return await tools.t({ n: null })', $bridge)->text)->toBe('{"ok":true,"result":{},"logs":[],"toolCalls":1}')
        ->and($bridge->droppedNulls())->toBe(['t.n']);
});

it('throws ToolCallFailed for a mismatch, so the tool does not run', function () {
    $bridge = new ClosureBridge(['t' => [['type' => 'object', 'properties' => ['v' => ['oneOf' => [['type' => 'number'], ['type' => 'integer']]]]], fn () => 1]]);

    expect(fn () => $bridge->call('t', ['v' => 3]))->toThrow(ToolCallFailed::class, 'matches more than one')
        ->and($bridge->ran)->toBe([]);
});
