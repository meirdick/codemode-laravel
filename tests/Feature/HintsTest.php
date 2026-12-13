<?php

declare(strict_types=1);

use CodeMode\ErrorType;
use CodeMode\Exceptions\ToolCallFailed;
use CodeMode\Laravel\Bridge\SchemaCheck;
use CodeMode\Laravel\Bridge\ToolCall;
use CodeMode\Laravel\Facades\Runner;
use CodeMode\Laravel\Hints;
use CodeMode\Laravel\Host;
use CodeMode\Laravel\HostOptions;
use CodeMode\Laravel\Tests\Fixtures\ClosureBridge;
use CodeMode\RunError;
use CodeMode\RunInputs;
use CodeMode\RunResult;

function hintBridge(): ClosureBridge
{
    return new ClosureBridge([
        'list_orders' => [['type' => 'object'], fn () => ['orders' => [['id' => 1, 'total' => 2]], 'next' => null]],
        'get_order' => [['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'note' => ['type' => 'string']], 'required' => ['id']], fn (array $a) => ['id' => $a['id']]],
        'create_refund' => [['type' => 'object'], fn () => 'refund 1 created'],
        'fail' => [['type' => 'object'], fn () => throw new ToolCallFailed('no')],
    ]);
}

function errorText(string $source, ?ClosureBridge $bridge = null): string
{
    return json_decode(app(Host::class)->execute($source, $bridge ?? hintBridge())->text)->error->message;
}

it('adds the never-called hint to the note when the program defines one function and never calls it', function () {
    $answer = app(Host::class)->execute("async function main() {\n  return await tools.list_orders({});\n}", hintBridge());

    expect(json_decode($answer->text)->note)->toBe('The program returned no value. End it with return <answer>. The program defines main but never calls it. End it with return await main();');

    $arrow = app(Host::class)->execute('const run = async () => { return 1 };', hintBridge());

    expect(json_decode($arrow->text)->note)->toContain('The program defines run but never calls it. End it with return await run();');
});

it('does not call the function itself', function () {
    $bridge = hintBridge();

    app(Host::class)->execute('async function main() { await tools.create_refund({}); }', $bridge);

    expect($bridge->ran)->toBe([]);
});

it('gives no never-called hint when the name occurs elsewhere or two functions exist', function () {
    expect(Hints::neverCalled('async function main() { return 1 } main();'))->toBeNull()
        ->and(Hints::neverCalled('async function a() {} async function b() {}'))->toBeNull()
        ->and(Hints::neverCalled('const x = 1;'))->toBeNull()
        ->and(Hints::neverCalled('// async function main() {}'."\nconst x = 1"))->toBeNull();
});

it('names an unknown tool with up to 3 similar names from definitions() of this run only', function () {
    $message = errorText('return await tools.get_orders({ id: 1 })');

    expect($message)->toContain('tools.get_orders is not a tool. Similar tools: get_order, list_orders.');

    // One bridge object serves one run.
    $hidden = fn () => new ClosureBridge(['get_order' => [['type' => 'object'], fn () => 1]]);

    expect(errorText('return await tools.delete_order({})', $hidden()))->toContain('tools.delete_order is not a tool. Similar tools: get_order.')
        ->and(errorText('return await tools.delete_order({})', $hidden()))->not->toContain('delete_all');

    expect(Hints::similar('zzzzzzzzzz', ['get_order']))->toBe([])
        ->and(Hints::unknownTools('tools.qqqqqqqqq()', ['get_order']))->toBe(['tools.qqqqqqqqq is not a tool.']);
});

dataset('shape texts', [
    'V8' => ["TypeError: Cannot read properties of undefined (reading 'map')"],
    'V8 not a function' => ['TypeError: result.map is not a function'],
    'V8 not iterable' => ['TypeError: result is not iterable'],
    'QuickJS' => ["TypeError: cannot read property 'map' of undefined"],
    'QuickJS not a function' => ['TypeError: not a function'],
]);

it('describes the last tool result on a TypeError of the V8, QuickJS and interpreter texts', function (string $message) {
    $calls = [new ToolCall('list_orders', ToolCall::RAN, ['orders' => [['id' => 1]], 'next' => null])];

    expect(Hints::forError(new RunError(ErrorType::Runtime, $message), 'x', ['list_orders'], $calls))
        ->toContain('The last tool result (tools.list_orders) was an object with keys orders, next.');
})->with('shape texts');

it('describes the last tool result with the interpreter text', function () {
    $message = errorText("const r = await tools.list_orders({});\nreturn r.map((o) => o.id);");

    expect($message)->toStartWith('TypeError:')
        ->and($message)->toContain('The last tool result (tools.list_orders) was an object with keys orders, next.');
});

it('describes arrays, strings, numbers and null', function () {
    expect(Hints::describe([['id' => 1, 'name' => 'x'], ['id' => 2]]))->toBe('an array of 2 items whose first item has keys id, name')
        ->and(Hints::describe([]))->toBe('an array of 0 items')
        ->and(Hints::describe(['a']))->toBe('an array of 1 item whose first item is a string')
        ->and(Hints::describe(new stdClass))->toBe('an object with no keys')
        ->and(Hints::describe('x'))->toBe('a string')
        ->and(Hints::describe(1.5))->toBe('a number')
        ->and(Hints::describe(null))->toBe('null')
        ->and(Hints::describe(array_fill_keys(range('a', 'y'), 1)))->toBe('an object with keys a, b, c, d, e, f, g, h, i, j, k, l, m, n, o, p, q, r, s, t, and 5 more');
});

it('describes nested arrays to 3 levels only', function () {
    expect(Hints::describe([[[['x']]]]))->toBe('an array of 1 item whose first item is an array of 1 item whose first item is an array of 1 item whose first item is an array of 1 item')
        ->and(Hints::describe([[['x']]]))->toBe('an array of 1 item whose first item is an array of 1 item whose first item is an array of 1 item whose first item is a string')
        ->and(Hints::describe([[[[['id' => 1]]]]]))->toBe('an array of 1 item whose first item is an array of 1 item whose first item is an array of 1 item whose first item is an array of 1 item');
});

it('uses the last call before the error', function () {
    $message = errorText("await tools.list_orders({});\nconst s = await tools.create_refund({});\nreturn s.map((x) => x);");

    expect($message)->toContain('The last tool result (tools.create_refund) was a string.');
});

it('adds the null hint on a schema error for null in an optional field', function () {
    expect(errorText('return await tools.get_order({ id: 1, note: null })'))
        ->toContain('Leave out an optional argument instead of passing null.');
});

it('adds the TypeScript hint on a syntax error in a source with TypeScript syntax', function (string $source) {
    expect(errorText($source))->toContain('Write plain JavaScript, not TypeScript.');
})->with([
    'parameter type' => ['const f = (x: number) => x; return f(1);'],
    'declared type' => ['const total: number = 1; return total;'],
    'interface' => ["interface Order { id: number }\nreturn 1;"],
    'type alias' => ["type Id = string;\nreturn 1;"],
    'as' => ['const o = (await tools.list_orders({})) as Orders; return o;'],
]);

it('gives no TypeScript hint for plain JavaScript or an object literal', function () {
    expect(Hints::looksLikeTypeScript('const o = { a: 1, b: Math.max(1, 2) }; return o;'))->toBeFalse()
        ->and(Hints::looksLikeTypeScript('return "x as Type"'))->toBeFalse()
        ->and(errorText('const = 1;'))->not->toContain('TypeScript');
});

it('adds the unhandled-rejection hint', function () {
    expect(errorText('tools.fail({}); return 1'))->toStartWith('Unhandled rejection: ')
        ->toContain('Await each tool call or add .catch() to it.');
});

it('lists the calls that ran on a failure, and not the refused or failed ones', function () {
    $message = errorText(<<<'JS'
        await tools.create_refund({});
        await tools.list_orders({});
        await tools.list_orders({});
        try { await tools.get_order({ id: "x" }) } catch {}
        try { await tools.fail({}) } catch {}
        throw new Error("stop");
        JS);

    expect($message)->toBe('Error: stop. These tool calls ran: create_refund (1), list_orders (2). Do not repeat calls that change data.');
});

it('gives no calls hint when no call ran', function () {
    expect(errorText('throw new Error("x")'))->toBe('Error: x');
});

it('gives the runner message with hints false', function () {
    config()->set('codemode.hints', false);

    expect(errorText("await tools.create_refund({});\nconst r = await tools.list_orders({});\nreturn r.map((x) => x);"))
        ->not->toContain('The last tool result')
        ->not->toContain('These tool calls ran');

    $answer = app(Host::class)->execute('async function main() { return 1 }', hintBridge());

    expect(json_decode($answer->text)->note)->toBe('The program returned no value. End it with return <answer>.');
});

it('never changes a value', function () {
    Runner::fake(RunResult::success('{"a":1}', new RunInputs(1, 1), toolCalls: 0));

    expect(app(Host::class)->execute('tools.unknown_tool; return 1', hintBridge())->text)->toBe('{"ok":true,"result":{"a":1},"logs":[],"toolCalls":0}');
});

// F01: the never-called hint covers only a top-level function (rule 14.27).

it('gives no never-called hint for a named function expression inside a call or an object', function () {
    $map = app(Host::class)->execute("const out = await Promise.all([1, 2].map(async function fetchOne(id) { return tools.get_order({ id }); }));\nconsole.log(out.length);", hintBridge());
    $object = app(Host::class)->execute("const api = { run: async function go() { return 1; } };\nawait api.run();", hintBridge());

    expect($map->text)->not->toContain('never calls it')
        ->and(json_decode($map->text)->toolCalls)->toBe(2)
        ->and($object->text)->not->toContain('never calls it');
});

it('gives no never-called hint when the name is used in a template expression or a block', function () {
    expect(Hints::neverCalled("async function main() { return 1; }\nconsole.log(`http://x/\${await main()}`);"))->toBeNull()
        ->and(Hints::neverCalled('if (true) { const run = async () => 1; }'))->toBeNull()
        ->and(Hints::neverCalled('const f = async function main() { return 1 };'))->toBe('The program defines f but never calls it. End it with return await f();')
        ->and(Hints::neverCalled("const a = 1\nasync function main() { return a }"))->toBe('The program defines main but never calls it. End it with return await main();')
        ->and(Hints::neverCalled('const s = `async function main() {}`;'))->toBeNull()
        ->and(Hints::neverCalled('const r = /async function main\\(/; async function go() {}'))->toBe('The program defines go but never calls it. End it with return await go();');
});

// F02: the TypeScript hint needs TypeScript syntax.

it('gives no TypeScript hint for an object literal with null, a ternary or template text', function (string $source) {
    expect(errorText($source))->not->toContain(Hints::TYPESCRIPT);
})->with([
    'object literal with null' => ["const o = { a: 1, b: null, c: 2 };\nreturn o.a +;"],
    'call with object argument' => ["const r = await tools.get_order({ id: 1, note: String(2) });\nconst x = Math, y = { k: Math, j: 1 };\nreturn (r;"],
    'ternary else branch' => ["const xs = [1,2].map(i => i > 1 ? String(i) : Number).filter(x => { return x })\nreturn xs +;"],
    'template text' => ["const t = `treat it as Object`;\nreturn t +;"],
    'comment' => ["// function f(a: string) {}\nreturn 1 +;"],
]);

it('adds the TypeScript hint for a function parameter, a return type and a method', function (string $source) {
    expect(errorText($source))->toContain(Hints::TYPESCRIPT);
})->with([
    'function parameter' => ['function f(a: string, b?: number) { return a } return f("x");'],
    'async arrow' => ['const f = async (id: number) => id; return f(1);'],
    'return type' => ['async function f(): Promise<number> { return 1 } return f();'],
    'arrow return type' => ['const f = (a): number => a; return f(1);'],
    'method' => ['const o = { get(id: number) { return id } }; return o.get(1);'],
]);

// F07: the shape hint uses the last call before the error.

it('gives no shape hint when the last call before the error failed', function () {
    $message = errorText("await tools.list_orders(); let x; try { x = await tools.fail(); } catch {}\nreturn x.items;");

    expect($message)->toStartWith('TypeError:')
        ->and($message)->not->toContain('The last tool result');

    expect(Hints::shape([new ToolCall('list_orders', ToolCall::RAN, []), new ToolCall('get_order', ToolCall::REFUSED)]))->toBeNull()
        ->and(Hints::shape([]))->toBeNull();
});

it('gives no shape hint for the TypeError of a name that is not a tool', function () {
    $message = errorText("await tools.list_orders();\nawait tools.nope();");

    expect($message)->toStartWith('TypeError: tools.nope is not a function')
        ->and($message)->toContain('tools.nope is not a tool.')
        ->and($message)->not->toContain('The last tool result');
});

// F11: the unknown-tool hint reads only code.

it('gives no unknown-tool hint for a local binding named tools, template text or a string', function () {
    expect(errorText("{ const tools = [1, 2]; console.log(tools.length); }\nnull.x;"))->not->toContain('is not a tool')
        ->and(errorText("console.log(`call tools.search first`);\nnull.x;"))->not->toContain('is not a tool')
        ->and(errorText("console.log('tools.search');\nnull.x;"))->not->toContain('is not a tool')
        ->and(Hints::unknownTools('const f = (tools) => tools.x; f()', ['a']))->toBe([])
        ->and(Hints::unknownTools('const n = `${tools.serch()}`;', ['search']))->toBe(['tools.serch is not a tool. Similar tools: search.']);
});

it('scans a 64 KB source fast', function () {
    foreach ([str_repeat('f(x):A ', 9000), str_repeat('(a: b, ', 9000), str_repeat('"', 30000), str_repeat('tools.a', 9000), str_repeat('as A ', 12000), str_repeat('`${', 9000), str_repeat('/[/', 9000)] as $index => $source) {
        $source = substr($source, 0, 65000).' +;';
        $started = microtime(true);

        Hints::looksLikeTypeScript($source);
        Hints::unknownTools($source, ['a']);
        Hints::neverCalled($source);
        Hints::resultNotReturned($source);

        expect((microtime(true) - $started) * 1000)->toBeLessThan(1000, "source {$index}");
    }
});

it('scans a 64 KB source with deep blocks and many returns fast', function () {
    $sources = [
        'async function main() { '.str_repeat('{ ', 6000).str_repeat('x => { return 1 } ', 2000).str_repeat('} ', 6000)."}\nmain();",
        'async function main() { '.str_repeat('if (a) { ', 2500).str_repeat('(() => { return 1 }); ', 1200).str_repeat('} ', 2500)."}\nmain();",
        'async function main() { return 1 } '.str_repeat("main();\n", 8000),
        str_repeat('async function f() { return 1 } ', 2000).'f();',
        str_repeat('(async () => { return 1 })(); ', 2000),
    ];

    foreach ($sources as $index => $source) {
        $started = microtime(true);

        Hints::resultNotReturned($source);
        Hints::forError(new RunError(ErrorType::Tool, 'Unhandled rejection: x'), $source, ['a'], []);

        expect(strlen($source))->toBeLessThan(66000)
            ->and((microtime(true) - $started) * 1000)->toBeLessThan(1000, "source {$index}");
    }
});

// Q2: a sentence ends before the first hint, and a tool outside code mode
// names execute_tools (rule 14.27).

it('ends the runner message with a period before the first hint', function () {
    expect(errorText('return await tools.get_orders({ id: 1 })'))
        ->toStartWith('TypeError: tools.get_orders is not a function. tools.get_orders is not a tool. Similar tools: get_order, list_orders.');

    expect(Hints::join('Error: x', ['A.']))->toBe('Error: x. A.')
        ->and(Hints::join('Error: x.', ['A.']))->toBe('Error: x. A.')
        ->and(Hints::join('Error: why?', ['A.']))->toBe('Error: why? A.')
        ->and(Hints::join('Error: x', []))->toBe('Error: x');
});

it('says that a tool of the server outside code mode runs with execute_tools', function () {
    $bridge = fn () => new ClosureBridge(['get_order' => [['type' => 'object'], fn () => 1]], other: ['delete_customer' => 'delete-customer']);

    $answer = app(Host::class)->execute('return await tools.delete_customer({ id: 1 })', $bridge(), HostOptions::mcp());
    $message = json_decode($answer->text)->error->message;

    expect($message)->toContain('tools.delete_customer is not in code mode. Run delete-customer with execute_tools, not in a program.')
        ->and($message)->not->toContain('tools.delete_customer is not a tool.');

    // Without execute_tools the text stays.
    $plain = app(Host::class)->execute('return await tools.delete_customer({ id: 1 })', $bridge(), HostOptions::ai());

    expect(json_decode($plain->text)->error->message)->toContain('tools.delete_customer is not a tool.')
        ->and(json_decode($plain->text)->error->message)->not->toContain('execute_tools');
});

// Q6: a pending tool promise, the keys of the object that was read, and the
// sentence about calls that change data (rule 14.27).

function shopHintBridge(bool $readOnly = false): ClosureBridge
{
    $order = fn () => ['id' => 7, 'customer' => ['id' => 2, 'name' => 'Ada', 'email' => 'a@example.com'], 'items' => [['sku' => 'X-1', 'quantity' => 2]]];
    $orders = ['type' => 'object', 'properties' => ['status' => ['type' => 'string'], 'customer_id' => ['type' => 'integer'], 'limit' => ['type' => 'integer']]];

    return new ClosureBridge([
        'list_orders' => [$orders, fn () => ['data' => [$order()], 'next_cursor' => null]],
        'get_order' => [['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id']], $order],
    ], annotations: $readOnly ? ['list_orders' => ['readOnlyHint' => true], 'get_order' => ['readOnlyHint' => true]] : []);
}

it('adds a hint when the program reads a tool promise that it did not await', function () {
    $answer = json_decode(app(Host::class)->execute('const r = tools.list_orders({}); return r.count;', shopHintBridge())->text);

    expect($answer->ok)->toBeTrue()
        ->and($answer->note)->toBe('The program returned no value. End it with return <answer>. The program reads the result of tools.list_orders() without await. Write await tools.list_orders(...).');

    // A value: the note holds the hint alone.
    $value = json_decode(app(Host::class)->execute('const r = tools.list_orders({}); return { orders: r };', shopHintBridge())->text);

    expect($value->result)->toEqual((object) ['orders' => new stdClass])
        ->and($value->note)->toBe('The program reads the result of tools.list_orders() without await. Write await tools.list_orders(...).');

    // An error: the hint takes the place of the shape hint.
    $message = errorText('const r = tools.list_orders({}); return r.data.length;', shopHintBridge());

    expect($message)->toBe("TypeError: Cannot read properties of undefined (reading 'length'). The program reads the result of tools.list_orders() without await. Write await tools.list_orders(...). These tool calls ran: list_orders (1). Do not repeat calls that change data.");

    // Destructuring a tool promise.
    expect(errorText('const { data } = tools.list_orders({}); return data.length;', shopHintBridge()))
        ->toContain('The program reads the result of tools.list_orders() without await.');
});

it('gives no pending-promise hint when the promise is awaited, passed to Promise.all or chained', function (string $source) {
    $answer = json_decode(app(Host::class)->execute($source, shopHintBridge())->text);

    expect(json_encode($answer))->not->toContain('without await');
})->with([
    'await later' => ['const p = tools.list_orders({}); const r = await p; return r.data.length;'],
    'Promise.all' => ['const p = tools.list_orders({}); const q = tools.get_order({ id: 1 }); const [a, b] = await Promise.all([p, q]); return a.data.length + b.id;'],
    'then' => ['const p = tools.list_orders({}); return await p.then((r) => r.data.length);'],
    'awaited call' => ['const r = await tools.list_orders({}); return r.data.length;'],
    'returned whole' => ['const r = tools.list_orders({}); return r;'],
    'reassigned' => ['let r = tools.list_orders({}); r = { data: [] }; return r.data.length;'],
    'in a string' => ['const s = "const r = tools.list_orders({}); r.data"; return s.length;'],
    // F1: a promise kept in an array or object and awaited later.
    'array, Promise.all later' => ['const a = tools.list_orders({}); const b = tools.get_order({ id: 1 }); const list = [a, b]; const [x, y] = await Promise.all(list); return [x.data.length, y.id];'],
    'object, awaited later' => ['const p = tools.list_orders({}); const jobs = { rows: p }; return (await jobs.rows).data.length;'],
    'array, Promise.race later' => ['const p = tools.list_orders({}); const arr = [p]; const r = await Promise.race(arr); return r.data.length;'],
    'array, loop with await' => ['const p = tools.list_orders({}); const q = tools.list_orders({ limit: 1 }); const all = [p, q]; let n = 0; for (const x of all) { n += (await x).data.length; } return n;'],
    'object, passed to a call' => ['const p = tools.list_orders({}); const jobs = { rows: p }; const v = await Promise.all(Object.values(jobs)); return v[0].data.length;'],
]);

it('adds the pending-promise hint when an array or object that holds the promise is read or returned', function (string $source) {
    $answer = json_decode(app(Host::class)->execute($source, shopHintBridge())->text);

    expect(json_encode($answer))->toContain('The program reads the result of tools.list_orders() without await.');
})->with([
    'returned in an array' => ['const r = tools.list_orders({}); return [r];'],
    'returned nested' => ['const r = tools.list_orders({}); return { all: { orders: r } };'],
    'object read' => ['const p = tools.list_orders({}); const jobs = { rows: p }; return jobs.rows.data.length;'],
    'array item read' => ['const p = tools.list_orders({}); const list = [p]; return list[0].data.length;'],
]);

it('names the keys of the nested object that the program read', function () {
    expect(errorText('const o = await tools.get_order({ id: 7 }); return o.customer.address.city;', shopHintBridge()))
        ->toContain('In the last tool result (tools.get_order), customer was an object with keys id, name, email.')
        ->not->toContain('The last tool result (tools.get_order) was');

    expect(errorText('const o = await tools.get_order({ id: 7 }); return o.items.sku.length;', shopHintBridge()))
        ->toContain('In the last tool result (tools.get_order), items was an array of 1 item whose first item has keys sku, quantity.');

    expect(errorText('const o = await tools.get_order({ id: 7 }); return o.customer.map((x) => x);', shopHintBridge()))
        ->toContain('In the last tool result (tools.get_order), customer was an object with keys id, name, email.');

    expect(errorText('const o = await tools.get_order({ id: 7 }); return o.customer.name.first.length;', shopHintBridge()))
        ->toContain('In the last tool result (tools.get_order), customer.name was a string.');

    // Inside an array item: the path names the item.
    expect(errorText("const r = await tools.list_orders({});\nreturn r.data.map((o) => o.customer.address.city);", shopHintBridge()))
        ->toContain('In the last tool result (tools.list_orders), data[0].customer was an object with keys id, name, email.');

    // A wrong top-level key keeps the top-level text.
    expect(errorText('const o = await tools.get_order({ id: 7 }); return o.buyer.name;', shopHintBridge()))
        ->toContain('The last tool result (tools.get_order) was an object with keys id, customer, items.');
});

it('says "Do not repeat calls that change data." only when a tool in scope can change data', function () {
    $source = 'await tools.list_orders({}); throw new Error("stop");';

    expect(errorText($source, shopHintBridge()))->toBe('Error: stop. These tool calls ran: list_orders (1). Do not repeat calls that change data.')
        ->and(errorText($source, shopHintBridge(readOnly: true)))->toBe('Error: stop. These tool calls ran: list_orders (1).');
});

// Q3: keys that the schema does not list pass the check. The answer names
// them, the tool and its keys. The call still runs (rule 14.27).

it('names an unknown argument key of a tool whose schema lists its properties', function () {
    $bridge = shopHintBridge();
    $answer = json_decode(app(Host::class)->execute('const r = await tools.list_orders({ state: "paid" }); return r.data.length;', $bridge)->text);

    expect($answer->ok)->toBeTrue()
        ->and($answer->result)->toBe(1)
        ->and($answer->note)->toBe('tools.list_orders has no argument state. Its arguments are status, customer_id, limit.')
        ->and($bridge->ran)->toBe([['list_orders', ['state' => 'paid']]]);

    $two = json_decode(app(Host::class)->execute('await tools.list_orders({ state: "paid", region: "eu", limit: 5 }); await tools.list_orders({ state: "x" }); return 1;', shopHintBridge())->text);

    expect($two->note)->toBe('tools.list_orders has no arguments state, region. Its arguments are status, customer_id, limit.');

    // On an error the hint follows the message.
    expect(errorText('await tools.list_orders({ state: "paid" }); throw new Error("stop");', shopHintBridge()))
        ->toBe('Error: stop. tools.list_orders has no argument state. Its arguments are status, customer_id, limit. These tool calls ran: list_orders (1). Do not repeat calls that change data.');
});

it('drops the unknown-key hint when the tool refused the call and its message names each key (F2)', function () {
    $schema = ['type' => 'object', 'properties' => ['status' => ['type' => 'string'], 'limit' => ['type' => 'integer']]];
    $refuses = fn () => new ClosureBridge(['list_orders' => [$schema, fn () => throw new ToolCallFailed('Unknown argument [state]. Allowed: status, limit.')]]);

    expect(errorText('return await tools.list_orders({ state: "paid" });', $refuses()))
        ->toBe('Unknown argument [state]. Allowed: status, limit.');

    // A refusal that does not name the key keeps the hint.
    $other = fn () => new ClosureBridge(['list_orders' => [$schema, fn () => throw new ToolCallFailed('The service is down.')]]);

    expect(errorText('return await tools.list_orders({ state: "paid" });', $other()))
        ->toContain('tools.list_orders has no argument state. Its arguments are status, limit.');

    // A call that ran keeps the hint, also when the message of a later error names the key.
    expect(errorText('await tools.list_orders({ state: "paid" }); throw new Error("bad state");', shopHintBridge()))
        ->toContain('tools.list_orders has no argument state.');
});

it('checks the unknown-key cases of the fixture', function () {
    foreach (json_decode(file_get_contents(__DIR__.'/../Fixtures/unknown-keys.json'), true) as $case) {
        expect(SchemaCheck::unknownKeys($case['schema'], $case['arguments']))->toBe($case['unknown'], $case['name']);
    }
});
