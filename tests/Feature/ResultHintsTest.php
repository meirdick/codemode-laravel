<?php

declare(strict_types=1);

use CodeMode\Exceptions\ToolCallFailed;
use CodeMode\Laravel\Envelope;
use CodeMode\Laravel\Hints;
use CodeMode\Laravel\Host;
use CodeMode\Laravel\Tests\Fixtures\ClosureBridge;

/*
 * The hints of a run that succeeded with a result that points to a fault
 * of the program (SPEC.md rule 14.27): a null where a tool result had a
 * value (fault B of the chat-client trial), and a whole tool result in the
 * result (fault C).
 */

/**
 * 40 orders: the JSON is about 3.6 KB.
 *
 * @return list<array<string, mixed>>
 */
function bigOrders(): array
{
    return array_map(fn (int $i): array => ['id' => $i, 'status' => 'open', 'total_cents' => $i * 100, 'customer' => "customer-{$i}@example.com"], range(1, 40));
}

/**
 * A list in a list, $levels deep, with 1 at the bottom.
 */
function deepList(int $levels): array
{
    $value = 1;

    for ($i = 0; $i < $levels; $i++) {
        $value = [$value];
    }

    return $value;
}

function resultBridge(): ClosureBridge
{
    return new ClosureBridge([
        't' => [['type' => 'object'], fn () => ['conversation' => ['subject' => 'Hi'], 'analysis' => ['score' => 7]]],
        'u' => [['type' => 'object'], fn () => ['items' => [['id' => 1]], 'count' => 1]],
        'v' => [['type' => 'object'], fn () => 'text'],
        'w' => [['type' => 'object'], fn () => 5],
        'n' => [['type' => 'object'], fn () => null],
        'deep_null' => [['type' => 'object'], fn () => ['a' => ['b' => null], 'c' => 1]],
        'big' => [['type' => 'object'], fn () => bigOrders()],
        'big_object' => [['type' => 'object'], fn () => ['orders' => bigOrders(), 'ratio' => 1.0]],
        'small' => [['type' => 'object'], fn () => ['id' => 1, 'name' => 'Ada']],
        'sized' => [['type' => 'object'], fn (array $a) => ['pad' => str_repeat('x', $a['n'] - 10)]],
        'fail' => [['type' => 'object'], fn () => throw new ToolCallFailed('no')],
        'user' => [['type' => 'object'], fn () => ['name' => 'Ada', 'manager' => null]],
        'user2' => [['type' => 'object'], fn () => ['name' => 'Ada', 'boss_id' => null]],
        'list_null' => [['type' => 'object'], fn () => [1, null]],
        'deep' => [['type' => 'object'], fn () => deepList(480)],
    ]);
}

/**
 * The answer of one run, decoded with objects.
 */
function runAnswer(string $source): stdClass
{
    return json_decode(app(Host::class)->execute($source, resultBridge())->text);
}

const SHAPE_T = 'The last result of tools.t was an object with keys conversation, analysis.';

// Fault B3: a null that no tool gave.

it('names the tool result shapes when the result is null and no tool result was null', function () {
    $answer = runAnswer('const r = await tools.t({ id: 1 }); return r.score ?? null;');

    expect($answer->result)->toBeNull()
        ->and($answer->note)->toBe('The result is null, but no tool result was null. Make sure that each field that the program reads exists. '.SHAPE_T);
});

it('says that the program returned undefined, in place of the note of a run with no value, when the program has a top-level return', function () {
    // The repro of fault B: the field score does not exist.
    $answer = runAnswer('return (await tools.t({ id: 1 })).score');

    expect($answer->result)->toBeNull()
        ->and($answer->note)->toBe('The program returned undefined. Make sure that each field that the program reads exists. '.SHAPE_T);
});

it('keeps the note of a run with no value with hints false, also with a top-level return', function () {
    config()->set('codemode.hints', false);

    expect(runAnswer('return (await tools.t({ id: 1 })).score')->note)->toBe(Envelope::NO_VALUE_NOTE);
});

it('gives no null hint when the program reads a key whose value in a tool result is null', function (string $source) {
    expect(runAnswer($source))->not->toHaveProperty('note');
})->with([
    'the read value is null' => ['const u = await tools.user({}); return u.manager;'],
    'with ?? null' => ['const u = await tools.user({}); return u.manager ?? null;'],
    'with brackets' => ['const u = await tools.user({}); return u["manager"];'],
    'destructured' => ['const { manager } = await tools.user({}); return manager;'],
    'below the first level' => ['const r = await tools.deep_null({}); return r.a.b;'],
    'in an array of the result' => ['const u = await tools.user({}); return [u.manager];'],
    'an array item of a tool result is null' => ['const l = await tools.list_null({}); return l[5] ?? null;'],
]);

it('gives only the note of a run with no value when the program reads a key whose value in a tool result is null', function () {
    expect(runAnswer('const u = await tools.user({}); return u.manager?.name;')->note)->toBe(Envelope::NO_VALUE_NOTE);
});

it('gives the null hint when the null of a tool result is under a key that the source does not name', function (string $source, string $lead) {
    expect(runAnswer($source)->note)
        ->toBe($lead.'Make sure that each field that the program reads exists. The last result of tools.user2 was an object with keys name, boss_id.');
})->with([
    'result null' => ['const u = await tools.user2({}); return u.boss ?? null;', 'The result is null, but no tool result was null. '],
    'result undefined' => ['const u = await tools.user2({}); return u.boss;', 'The program returned undefined. '],
]);

it('keeps the null hint when a tool result is deep, because the shape stops after 3 levels of arrays', function () {
    $note = runAnswer('const d = await tools.deep({}); return null;')->note;

    expect($note)->toBe('The result is null, but no tool result was null. Make sure that each field that the program reads exists. '
        .'The last result of tools.deep was an array of 1 item whose first item is an array of 1 item whose first item is an array of 1 item whose first item is an array of 1 item.');
});

it('gives only the no-value note when the program has no top-level return', function (string $source) {
    expect(runAnswer($source)->note)->toBe(Envelope::NO_VALUE_NOTE);
})->with([
    'no return' => ['await tools.t({ id: 1 });'],
    'return in a nested function only' => ['const r = await tools.t({ id: 1 }); [1].map((x) => { return x; });'],
    'return in a string' => ['const r = await tools.t({ id: 1 }); const s = "return r.score";'],
]);

it('names the shapes when the result holds null at its first level and no tool result holds null', function (string $source) {
    $answer = runAnswer($source);

    expect($answer->note)->toBe('The result holds null, but no tool result holds null. Make sure that each field that the program reads exists. '.SHAPE_T);
})->with([
    'array item' => ['const r = await tools.t({ id: 1 }); return [r.score];'],
    'object value' => ['const r = await tools.t({ id: 1 }); return { score: r.score ?? null, subject: r.conversation.subject };'],
]);

it('gives no null hint when a tool result is null or holds null', function (string $source) {
    expect(runAnswer($source))->not->toHaveProperty('note');
})->with([
    'the tool returned null' => ['return await tools.n({});'],
    'a tool returned null, the program read another' => ['await tools.n({}); const r = await tools.t({}); return r.score ?? null;'],
    'a value of the tool is null' => ['const r = await tools.deep_null({}); return { b: r.a.b };'],
    'an item of the tool is null' => ['const r = await tools.deep_null({}); return [r.a.b, r.c];'],
]);

it('gives the null hint for a null result when a tool result holds null below its first level', function () {
    expect(runAnswer('const r = await tools.deep_null({}); return r.x ?? null;')->note)
        ->toBe('The result is null, but no tool result was null. Make sure that each field that the program reads exists. The last result of tools.deep_null was an object with keys a, c.');
});

it('gives no null hint when no call ran', function (string $source) {
    expect(runAnswer($source))->not->toHaveProperty('note');
})->with([
    'no call' => ['return null;'],
    'no call, null in an array' => ['return [null, 1];'],
    'the only call failed' => ['try { await tools.fail({}); } catch (e) {} return null;'],
]);

it('gives no null hint for null below the first level of the result, or for a value', function (string $source) {
    expect(runAnswer($source))->not->toHaveProperty('note');
})->with([
    'second level' => ['const r = await tools.t({}); return { a: { score: r.score ?? null } };'],
    'a value' => ['const r = await tools.t({}); return r.analysis.score;'],
    'false' => ['const r = await tools.t({}); return false;'],
    'zero' => ['const r = await tools.t({}); return 0;'],
    'empty array' => ['const r = await tools.t({}); return [];'],
]);

it('gives the pending-promise hint and no null hint for a tool promise that was not awaited', function () {
    $note = runAnswer('const r = tools.t({ id: 1 }); return r.score ?? null;')->note;

    expect($note)->toBe('The program reads the result of tools.t() without await. Write await tools.t(...).');
});

it('names the last result of each tool, at most 3 tools, the last ones', function () {
    $note = runAnswer('await tools.small({}); await tools.t({}); await tools.u({}); await tools.v({}); await tools.w({}); await tools.u({}); return null;')->note;

    expect($note)->toBe('The result is null, but no tool result was null. Make sure that each field that the program reads exists. '
        .'The last result of tools.v was a string. The last result of tools.w was a number. The last result of tools.u was an object with keys items, count.');
});

// Fault C: a whole tool result in the result.

it('says that the result is a whole tool result above 2048 bytes and does not change the result', function () {
    $text = app(Host::class)->execute('return await tools.big({});', resultBridge())->text;
    $answer = json_decode($text);
    $bytes = strlen(json_encode(bigOrders()));

    expect($bytes)->toBeGreaterThan(Hints::WHOLE_RESULT_BYTES)
        ->and($text)->toStartWith('{"ok":true,"result":'.json_encode(bigOrders()).',')
        ->and($answer->note)->toBe("The result is the whole result of tools.big ({$bytes} bytes). Return only the fields and numbers that the answer needs. Calculate counts and sums in the program.");
});

it('says that the result holds a whole tool result as an item or a value of its first level', function (string $source) {
    $bytes = strlen(json_encode(bigOrders()));

    expect(runAnswer($source)->note)->toBe("The result holds the whole result of tools.big ({$bytes} bytes). Return only the fields and numbers that the answer needs. Calculate counts and sums in the program.");
})->with([
    'array item' => ['const orders = await tools.big({}); return [orders.length, orders];'],
    'object value' => ['const orders = await tools.big({}); return { count: orders.length, orders };'],
]);

it('names each tool whose whole result the result holds', function () {
    $orders = strlen(json_encode(bigOrders()));
    $object = strlen(json_encode(['orders' => bigOrders(), 'ratio' => 1]));

    expect(runAnswer('const [a, b, c] = await Promise.all([tools.big({}), tools.big_object({}), tools.small({})]); return { a, b, c };')->note)
        ->toBe("The result holds the whole results of tools.big ({$orders} bytes) and tools.big_object ({$object} bytes). Return only the fields and numbers that the answer needs. Calculate counts and sums in the program.");
});

it('counts the copies of one whole tool result', function () {
    $bytes = strlen(json_encode(bigOrders()));
    $two = 2 * $bytes;

    expect(runAnswer('const a = await tools.big({}); const b = await tools.big({}); return [a, b];')->note)
        ->toBe("The result holds the whole results of tools.big (2 results, {$two} bytes). Return only the fields and numbers that the answer needs. Calculate counts and sums in the program.")
        ->and(runAnswer('const a = await tools.big({}); const b = await tools.big_object({}); return { a, b, c: a };')->note)
        ->toStartWith("The result holds the whole results of tools.big (2 results, {$two} bytes) and tools.big_object (");
});

it('gives the whole-result hint only above 2048 bytes', function (int $size, bool $hint) {
    $answer = runAnswer("return await tools.sized({ n: {$size} });");

    expect(strlen(json_encode($answer->result)))->toBe($size)
        ->and(property_exists($answer, 'note'))->toBe($hint);
})->with([
    '196 bytes' => [196, false],
    '1702 bytes' => [1702, false],
    '2048 bytes' => [2048, false],
    '2049 bytes' => [2049, true],
    '3533 bytes' => [3533, true],
]);

it('gives no whole-result hint for a changed result, a part of it, or a whole result below the first level', function (string $source) {
    expect(runAnswer($source))->not->toHaveProperty('note');
})->with([
    'one item less' => ['const o = await tools.big({}); return o.slice(1);'],
    'a field less' => ['const o = await tools.big({}); return o.map(({ customer, ...rest }) => rest);'],
    'second level' => ['const o = await tools.big({}); return { data: { orders: o } };'],
    'the numbers' => ['const o = await tools.big({}); return { count: o.length, sum: o.reduce((s, x) => s + x.total_cents, 0) };'],
]);

it('gives no result hints with hints false', function (string $source) {
    config()->set('codemode.hints', false);

    expect(runAnswer($source))->not->toHaveProperty('note');
})->with([
    'whole result' => ['return await tools.big({});'],
    'null' => ['const r = await tools.t({}); return r.score ?? null;'],
]);

it('runs the advice of the unknown-result line for a text, an array and an object result (14.28)', function (string $tool, string $expected) {
    $answer = runAnswer("return JSON.stringify(await tools.{$tool}({})).slice(0, 500);");

    expect($answer->result)->toBe($expected)
        ->and($answer)->not->toHaveProperty('note');
})->with([
    'text' => ['v', '"text"'],
    'array' => ['list_null', '[1,null]'],
    'object' => ['small', '{"id":1,"name":"Ada"}'],
]);
