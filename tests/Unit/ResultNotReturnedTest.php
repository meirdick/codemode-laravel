<?php

declare(strict_types=1);

use CodeMode\ErrorType;
use CodeMode\Laravel\Hints;
use CodeMode\RunError;

// The "result not returned" hint (rule 14.27): the scan only, no runner.

const SCAN_MAIN_HINT = 'The program calls main() but does not return its result. Replace the last statement with return await main();';

const SCAN_IIFE_HINT = 'The program calls an async function but does not return its result. Start the last statement with return.';

it('gives the hint for each form of a dropped call of a top-level async function', function (string $source, string $hint) {
    expect(Hints::resultNotReturned($source))->toBe($hint)
        ->and(Hints::forNoValue($source))->toBe($hint);
})->with([
    'bare call' => ["async function main() {\n  return await tools.list_orders({});\n}\nmain();", SCAN_MAIN_HINT],
    'no semicolon' => ["async function main() { return 1 }\nmain()", SCAN_MAIN_HINT],
    'spaces and semicolons after' => ["async function main() { return 1 }\nmain() ;\n\n;", SCAN_MAIN_HINT],
    'comment after' => ["async function main() { return 1 }\nmain(); // run it", SCAN_MAIN_HINT],
    'awaited call' => ["async function main() { return 1 }\nawait main();", SCAN_MAIN_HINT],
    'then' => ["async function main() { return 1 }\nmain().then((r) => console.log(r));", SCAN_MAIN_HINT],
    'catch' => ["async function main() { return 1 }\nmain().catch((e) => console.log(e.message));", SCAN_MAIN_HINT],
    'chain' => ["async function main() { return 1 }\nmain()\n  .then(console.log)\n  .catch(console.error)\n  .finally(() => {});", SCAN_MAIN_HINT],
    'awaited chain' => ["async function main() { return 1 }\nawait main().then(console.log);", SCAN_MAIN_HINT],
    'const arrow' => ["const main = async () => {\n  return 1;\n};\nmain();", SCAN_MAIN_HINT],
    'let function expression' => ["let main = async function () { return 1 }\nmain()", SCAN_MAIN_HINT],
    'var arrow with one parameter' => ["var main = async x => { return x ?? 1 }\nmain();", SCAN_MAIN_HINT],
    'spaces in the argument list' => ["async function main() { return 1 }\nmain( );", SCAN_MAIN_HINT],
    'then with arguments' => ["async function main() { return 1 }\nmain().then((r) => console.log(r), (e) => console.log(e));", SCAN_MAIN_HINT],
    'after an if block' => ["async function main() { return 1 }\nif (true) { console.log(1) }\nmain();", SCAN_MAIN_HINT],
    'after a call with no semicolon' => ["async function main() { return 1 }\nconsole.log(1)\nmain()", SCAN_MAIN_HINT],
    'return null' => ["async function main() { return null }\nmain();", SCAN_MAIN_HINT],
    'arrow with an expression body' => ["const main = async () => tools.list_orders({});\nmain();", SCAN_MAIN_HINT],
    'return in an if block and a loop' => ["async function main() {\n  for (const x of [1]) { if (x) { return x; } }\n}\nmain();", SCAN_MAIN_HINT],
    'return after a nested function' => ["async function main() {\n  const xs = [1].map((x) => { return x * 2; });\n  return xs;\n}\nmain();", SCAN_MAIN_HINT],
    'helper async function' => ["async function load() { return 1 }\nasync function main() { return await load() + await load() }\nmain();", SCAN_MAIN_HINT],
    'other name' => ['async function run() { return 1 } run();', 'The program calls run() but does not return its result. Replace the last statement with return await run();'],
    'code before the function' => ["const ids = [1, 2];\nasync function main() { return ids }\nmain();", SCAN_MAIN_HINT],
    'async IIFE' => ["(async () => {\n  return await tools.list_orders({});\n})();", SCAN_IIFE_HINT],
    'awaited async IIFE' => ["await (async () => {\n  return 1;\n})();", SCAN_IIFE_HINT],
    'async function IIFE' => ['(async function () { return 1 })()', SCAN_IIFE_HINT],
    'async IIFE with an expression body' => ['(async () => tools.list_orders({}))();', SCAN_IIFE_HINT],
    'async IIFE after a statement' => ["const a = 1;\n(async () => { return a })();", SCAN_IIFE_HINT],
]);

it('gives no hint for a program that returns the result', function (string $source) {
    expect(Hints::resultNotReturned($source))->toBeNull()
        ->and(Hints::forNoValue($source))->toBeNull();
})->with([
    'return' => ["async function main() { return 1 }\nreturn main();"],
    'return await' => ["async function main() { return 1 }\nreturn await main();"],
    'assigned and returned' => ["async function main() { return 1 }\nconst r = await main();\nreturn r;"],
    'promise returned' => ["async function main() { return 1 }\nconst p = main();\nreturn p;"],
    'return of a chain' => ["async function main() { return 1 }\nreturn main().then((r) => r);"],
    'returned IIFE' => ['return await (async () => { return 1 })();'],
    'assigned IIFE' => ["const r = await (async () => { return 1 })();\nreturn r;"],
    'form 2' => ['async () => { return 1 }'],
    'form 2 in parentheses' => ['(async () => { return 1 })'],
]);

it('gives no hint for text in strings, template text, regular expressions and comments', function (string $source) {
    expect(Hints::resultNotReturned($source))->toBeNull();
})->with([
    'string' => ["const s = 'async function main() { return 1 } main()';\nconsole.log(s)"],
    'template text' => ["console.log(`async function main() { return 1 }\nmain()`)"],
    'regular expression' => ["const r = /async function main\\(\\) { return 1 } main\\(\\)/;\nconsole.log(r)"],
    'line comment' => ["// async function main() { return 1 }\n// main();\nconsole.log(1)"],
    'block comment' => ["/* async function main() { return 1 }\nmain(); */\nconsole.log(1)"],
    'call in a comment' => ["async function main() { return 1 }\nconsole.log(1); // main();"],
    'declaration in a string' => ["const s = 'async function main() { return 1 }';\nmain();"],
]);

it('gives no hint when the function gives no value', function (string $source) {
    expect(Hints::resultNotReturned($source))->toBeNull();
})->with([
    'no return' => ["async function main() {\n  console.log(await tools.list_orders({}));\n}\nmain();"],
    'empty return' => ["async function main() { if (1) return; console.log(1) }\nmain();"],
    'return before a line break' => ["async function main() {\n  return\n}\nmain();"],
    'return only in a nested arrow' => ["async function main() {\n  const xs = [1].map((x) => { return x; });\n  console.log(xs);\n}\nmain();"],
    'return only in a nested function' => ["async function main() {\n  function f() { return 1 }\n  console.log(f());\n}\nmain();"],
    'return only in a method' => ["async function main() {\n  const o = { get(x) { return x } };\n  console.log(o.get(1));\n}\nmain();"],
    'IIFE with no return' => ['(async () => { console.log(1) })();'],
    'return undefined' => ["async function main() { await tools.get_order({ id: 1 }); return undefined }\nmain();"],
    'return void' => ["async function main() { return void tools.get_order({ id: 1 }) }\nmain();"],
    'return console.log' => ["async function main() {\n  const o = await tools.get_order({ id: 1 });\n  return console.log(o.total);\n}\nmain();"],
    'return console.table' => ["async function main() { return console . table([1]) }\nmain();"],
    'arrow with console.log as the body' => ["const main = async () => console.log(1);\nmain();"],
    'arrow with undefined as the body' => ["const main = async () => undefined;\nmain();"],
    'IIFE that returns console.log' => ['(async () => { return console.log(1) })();'],
]);

it('gives no hint for a call with arguments', function (string $source) {
    expect(Hints::resultNotReturned($source))->toBeNull()
        ->and(Hints::forNoValue($source))->toBeNull();
})->with([
    'one argument' => ["async function main(id) { return await tools.get_order({ id }) }\nmain(42);"],
    'awaited with an argument' => ["async function main(id) { return id }\nawait main(42);"],
    'with an argument and a chain' => ["async function main(id) { return id }\nmain(42).then(console.log);"],
    'a call of the function as the argument' => ["async function main() { return 1 }\nasync function show(x) { return x }\nshow(main());"],
]);

it('gives no hint when the call is the body of a control statement', function (string $source) {
    expect(Hints::resultNotReturned($source))->toBeNull()
        ->and(Hints::forNoValue($source))->toBeNull();
})->with([
    'if' => ["async function main() { return 1 }\nconst c = false;\nif (c) main();"],
    'if with await' => ["async function main() { return 1 }\nconst c = false;\nif (c) await main();"],
    'else' => ["async function main() { return 1 }\nconst c = true;\nif (c) {} else main();"],
    'while' => ["async function main() { return 1 }\nlet i = 0;\nwhile (i++ < 0) main();"],
    'for' => ["async function main() { return 1 }\nfor (const x of []) main();"],
    'for with a line break' => ["async function main() { return 1 }\nfor (let i = 0; i < 0; i++)\n  main();"],
    'with a chain' => ["async function main() { return 1 }\nconst c = false;\nif (c) main().then(console.log);"],
]);

it('gives no hint when the name is used elsewhere or declared twice', function (string $source) {
    expect(Hints::resultNotReturned($source))->toBeNull();
})->with([
    'called twice' => ["async function main() { return 1 }\nmain();\nmain();"],
    'used as a value' => ["async function main() { return 1 }\nconst f = main;\nmain();"],
    'recursion' => ["async function main(n) { return n > 0 ? await main(n - 1) : 0 }\nmain(3);"],
    'declared twice' => ["async function main() { return 1 }\nasync function main() { return 2 }\nmain();"],
    'object key' => ["async function main() { return 1 }\nconst o = { main: 1 };\nmain();"],
]);

it('gives no hint for other shapes', function (string $source) {
    expect(Hints::resultNotReturned($source))->toBeNull();
})->with([
    'not the last statement' => ["async function main() { return 1 }\nmain();\nconsole.log('done');"],
    'a top-level return elsewhere' => ["async function main() { return 1 }\nif (false) return 0\nmain();"],
    'a sync function' => ["function main() { return tools.list_orders({}) }\nmain();"],
    'an async generator' => ["async function* main() { yield 1; return 2 }\nmain();"],
    'a call inside a block' => ["async function main() { return 1 }\nif (true) { main(); }"],
    'a call as an argument' => ["async function main() { return 1 }\nconsole.log(main());"],
    'void' => ["async function main() { return 1 }\nvoid main();"],
    'a method of the same name' => ["async function main() { return 1 }\nconst o = { run() {} };\no.main();"],
    'a function inside a block' => ["{ async function main() { return 1 } }\nmain();"],
    'an unknown name' => ["async function main() { return 1 }\nrun();"],
    'never called' => ['async function main() { return 1 }'],
    'IIFE with a chain' => ['(async () => { return 1 })().then(console.log);'],
    'IIFE after a statement with no semicolon' => ["const a = 1\n(async () => { return a })();"],
    'two IIFEs' => ['(async () => { return 1 })(), (async () => { return 2 })();'],
    'a call of a property' => ["const api = { main: async () => 1 };\napi.main();"],
    'an expression after the call' => ["async function main() { return 1 }\nmain() + 1;"],
    'empty source' => [''],
    'only spaces' => ["  \n ;"],
]);

it('keeps the never-called hint for a function with no call', function () {
    expect(Hints::forNoValue('async function main() { return 1 }'))
        ->toBe('The program defines main but never calls it. End it with return await main();');
});

it('takes the place of the unhandled-rejection hint', function () {
    $error = new RunError(ErrorType::Tool, 'Unhandled rejection: tools.list_orders failed.');

    expect(Hints::forError($error, "async function main() { return await tools.list_orders({}) }\nmain();", ['list_orders'], []))
        ->toBe([SCAN_MAIN_HINT])
        ->and(Hints::forError($error, '(async () => { return await tools.list_orders({}) })();', ['list_orders'], []))
        ->toBe([SCAN_IIFE_HINT]);
});

it('keeps the unhandled-rejection hint when the hint does not apply', function (string $source) {
    $error = new RunError(ErrorType::Tool, 'Unhandled rejection: tools.list_orders failed.');

    expect(Hints::forError($error, $source, ['list_orders', 'get_order'], []))->toBe([Hints::UNHANDLED]);
})->with([
    'no function' => ['tools.list_orders({}); return 1'],
    'returned' => ["async function main() { return await tools.list_orders({}) }\nreturn main();"],
    'a top-level tool call that is not awaited' => ["tools.list_orders({});\nasync function main() { return 1 }\nmain();"],
    'a top-level tool call that is assigned' => ["const p = tools.list_orders({});\nasync function main() { return 1 }\nmain();"],
    'a tool call in the function that is not awaited' => ["async function main() {\n  tools.list_orders({});\n  return 1;\n}\nmain();"],
    'a then in the function that is not awaited' => ["async function main() {\n  tools.list_orders({}).then(() => 0);\n  const r = await tools.get_order({});\n  return r.n;\n}\nmain();"],
    'a promise in the function that is not awaited' => ["async function main() {\n  const p = tools.list_orders({});\n  const r = await tools.get_order({});\n  return r.n;\n}\nmain();"],
    'a returned tool call in a sync helper' => ["function load() { return tools.list_orders({}) }\nasync function main() { load(); return 1 }\nmain();"],
    'a tool call in Promise.all' => ["async function main() { return await Promise.all([tools.list_orders({})]) }\nmain();"],
    'a second async function that is dropped' => ["async function helper() { await tools.list_orders({}) }\nasync function main() { const r = await tools.get_order({}); return r.n }\nhelper();\nmain();"],
    'an async callback' => ["async function main() {\n  [1].forEach(async (x) => { await tools.list_orders({ x }) });\n  return 1;\n}\nmain();"],
    'a Promise that is not awaited' => ["async function main() {\n  Promise.reject(new Error('x'));\n  return 1;\n}\nmain();"],
    'a new Promise' => ["async function main() {\n  const p = new Promise((resolve, reject) => reject(new Error('x')));\n  return 1;\n}\nmain();"],
    'an IIFE with a tool call that is not awaited' => ["(async () => {\n  tools.list_orders({});\n  return 1;\n})();"],
    'an IIFE with an async callback' => ["(async () => {\n  [1].forEach(async () => { await tools.list_orders({}) });\n  return 1;\n})();"],
]);

it('keeps the hint on a run with no value when the program has other async code', function () {
    expect(Hints::forNoValue("async function helper() { await tools.list_orders({}) }\nasync function main() { return 1 }\nhelper();\nmain();"))->toBe(SCAN_MAIN_HINT)
        ->and(Hints::forNoValue("async function main() {\n  tools.list_orders({});\n  return 1;\n}\nmain();"))->toBe(SCAN_MAIN_HINT);
});

it('takes the place of the unhandled-rejection hint when each tool call and Promise is awaited', function () {
    $error = new RunError(ErrorType::Tool, 'Unhandled rejection: tools.list_orders failed.');
    $source = "async function main() {\n  const a = await tools.list_orders({});\n  const b = await Promise.all([1, 2]);\n  for (const x of a.data) { await tools.get_order({ id: x.id }); }\n  return [a, b];\n}\nmain().then(console.log);";

    expect(Hints::forError($error, $source, ['list_orders', 'get_order'], []))->toBe([SCAN_MAIN_HINT]);
});

it('gives the hint only on an unhandled rejection', function () {
    $source = "async function main() { return await tools.list_orders({}) }\nmain();";

    expect(Hints::forError(new RunError(ErrorType::Tool, 'tools.list_orders failed.'), $source, ['list_orders'], []))->toBe([]);
});
