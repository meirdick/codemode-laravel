<?php

declare(strict_types=1);

use CodeMode\Exceptions\ToolCallFailed;
use CodeMode\Laravel\Envelope;
use CodeMode\Laravel\Hints;
use CodeMode\Laravel\Host;
use CodeMode\Laravel\Tests\Fixtures\ClosureBridge;

// The "result not returned" hint through the host and the interpreter runner
// (rule 14.27). The real programs come from a test loop with an open-weight
// model (gpt-oss-20b) on the synthetic shop data.

const DROPPED_SHOP_TOOLS = ['list_orders', 'get_order', 'list_order_items', 'get_order_timeline', 'list_customers', 'search_customers', 'get_customer', 'search_products', 'get_product', 'get_inventory', 'list_refunds', 'create_refund', 'update_order_status', 'list_coupons', 'get_coupon_report', 'sales_summary', 'top_products'];

/**
 * A bridge with the 17 shop tool names. Each tool fails, or returns empty
 * lists.
 */
function droppedShopBridge(bool $fail): ClosureBridge
{
    $tools = [];

    foreach (DROPPED_SHOP_TOOLS as $name) {
        $tools[$name] = [['type' => 'object'], $fail
            ? fn () => throw new ToolCallFailed("tools.{$name} failed.")
            : fn () => ['data' => [], 'next_cursor' => null, 'products' => [], 'unknown_product_ids' => [], 'events' => []]];
    }

    return new ClosureBridge($tools);
}

/**
 * @return array<string, array{string, string}>
 */
function droppedPrograms(): array
{
    $programs = [];

    foreach (json_decode(file_get_contents(__DIR__.'/../Fixtures/result-not-returned.json'), true) as $program) {
        $programs["{$program['run']} turn {$program['turn']} ({$program['outcome']})"] = [$program['code'], $program['outcome']];
    }

    return $programs;
}

/**
 * The fix that the hint names: the last statement becomes return await main();
 */
function droppedWithFix(string $code): string
{
    return preg_replace('/\bmain\(\);?\s*$/D', 'return await main();', $code, 1, $count) ?? throw new RuntimeException('no fix');
}

const DROPPED_MAIN_HINT = 'The program calls main() but does not return its result. Replace the last statement with return await main();';

it('adds the hint after the note on a run with no value', function () {
    $bridge = new ClosureBridge(['list_orders' => [['type' => 'object'], fn () => ['orders' => []]]]);

    $answer = json_decode(app(Host::class)->execute("async function main() {\n  const r = await tools.list_orders({});\n  return r.orders;\n}\nmain();", $bridge)->text);

    expect($answer->ok)->toBeTrue()
        ->and($answer->result)->toBeNull()
        ->and($answer->note)->toBe(Envelope::NO_VALUE_NOTE.' '.DROPPED_MAIN_HINT)
        ->and($bridge->ran)->toHaveCount(1);
});

it('adds the hint for an awaited call, a chain and an async IIFE', function (string $source, string $hint) {
    $answer = json_decode(app(Host::class)->execute($source, droppedShopBridge(false))->text);

    expect($answer->ok)->toBeTrue()
        ->and($answer->note)->toBe(Envelope::NO_VALUE_NOTE.' '.$hint);
})->with([
    'awaited' => ["async function main() { return await tools.list_orders({}) }\nawait main();", DROPPED_MAIN_HINT],
    'then' => ["const main = async () => tools.list_orders({});\nmain().then((r) => console.log(r.data.length));", DROPPED_MAIN_HINT],
    'async IIFE' => ["(async () => {\n  return await tools.list_orders({});\n})();", 'The program calls an async function but does not return its result. Start the last statement with return.'],
]);

it('puts the hint in place of the unhandled-rejection hint', function () {
    $message = json_decode(app(Host::class)->execute("async function main() {\n  return await tools.list_orders({});\n}\nmain();", droppedShopBridge(true))->text)->error->message;

    expect($message)->toBe('Unhandled rejection: tools.list_orders failed. '.DROPPED_MAIN_HINT)
        ->and($message)->not->toContain(Hints::UNHANDLED);
});

it('keeps the unhandled-rejection hint when a top-level tool call is not awaited', function () {
    $message = json_decode(app(Host::class)->execute("tools.list_orders({});\nasync function main() { return 1 }\nmain();", droppedShopBridge(true))->text)->error->message;

    expect($message)->toBe('Unhandled rejection: tools.list_orders failed. '.Hints::UNHANDLED);
});

it('keeps the unhandled-rejection hint when a tool call in the function is not awaited', function (string $source) {
    $message = json_decode(app(Host::class)->execute($source, droppedShopBridge(true))->text)->error->message;

    expect($message)->toBe('Unhandled rejection: tools.list_orders failed. '.Hints::UNHANDLED);
})->with([
    'a dropped tool call' => ["async function main() {\n  tools.list_orders({});\n  return 1;\n}\nmain();"],
    'a dropped async function' => ["async function helper() { await tools.list_orders({}) }\nasync function main() { return 1 }\nhelper();\nmain();"],
    'an async IIFE with a dropped tool call' => ["(async () => {\n  tools.list_orders({});\n  return 1;\n})();"],
]);

it('gives no hint for a call with arguments', function () {
    $answer = json_decode(app(Host::class)->execute("async function main(id) {\n  return await tools.get_order({ id });\n}\nmain(42);", droppedShopBridge(false))->text);

    expect($answer->note)->toBe(Envelope::NO_VALUE_NOTE);
});

it('leaves out a hint that does not fit in 4096 bytes', function () {
    $message = function (string $text): string {
        $bridge = new ClosureBridge(['list_orders' => [['type' => 'object'], fn () => throw new ToolCallFailed($text)]]);

        return json_decode(app(Host::class)->execute("async function main() { return await tools.list_orders({}) }\nmain();", $bridge)->text)->error->message;
    };

    $long = str_repeat('é', 2000);
    $fits = str_repeat('é', 1900);

    expect($message($long))->toBe('Unhandled rejection: '.$long)
        ->and($message($fits))->toBe('Unhandled rejection: '.$fits.'. '.DROPPED_MAIN_HINT);
});

it('gives the value and no hint with the fix', function () {
    $answer = json_decode(app(Host::class)->execute("async function main() {\n  const r = await tools.list_orders({});\n  return r.data.length;\n}\nreturn await main();", droppedShopBridge(false))->text);

    expect($answer->result)->toBe(0)
        ->and($answer)->not->toHaveProperty('note');
});

it('gives no hint with hints false', function () {
    config()->set('codemode.hints', false);

    $source = "async function main() { return await tools.list_orders({}) }\nmain();";

    expect(json_decode(app(Host::class)->execute($source, droppedShopBridge(false))->text)->note)->toBe(Envelope::NO_VALUE_NOTE)
        ->and(json_decode(app(Host::class)->execute($source, droppedShopBridge(true))->text)->error->message)->toBe('Unhandled rejection: tools.list_orders failed.');
});

it('gives the hint for each real program with tools that fail, and not after the fix', function (string $code) {
    $message = json_decode(app(Host::class)->execute($code, droppedShopBridge(true))->text)->error->message;

    expect($message)->toStartWith('Unhandled rejection: ')
        ->and($message)->toContain(DROPPED_MAIN_HINT)
        ->and($message)->not->toContain(Hints::UNHANDLED);

    $fixed = json_decode(app(Host::class)->execute(droppedWithFix($code), droppedShopBridge(true))->text);

    expect($fixed->ok)->toBeFalse()
        ->and($fixed->error->message)->not->toStartWith('Unhandled rejection:')
        ->and($fixed->error->message)->not->toContain('does not return its result');
})->with(droppedPrograms());

it('gives the hint for each real program with tools that return empty lists, and not after the fix', function (string $code) {
    $answer = json_decode(app(Host::class)->execute($code, droppedShopBridge(false))->text);

    if ($answer->ok) {
        expect($answer->note)->toBe(Envelope::NO_VALUE_NOTE.' '.DROPPED_MAIN_HINT);
    } else {
        expect($answer->error->message)->toStartWith('Unhandled rejection: ')
            ->and($answer->error->message)->toContain(DROPPED_MAIN_HINT);
    }

    $fixed = app(Host::class)->execute(droppedWithFix($code), droppedShopBridge(false))->text;

    expect($fixed)->not->toContain('does not return its result')
        ->and($fixed)->not->toContain(Envelope::NO_VALUE_NOTE);
})->with(droppedPrograms());

it('gives the hint from the scan for each real program, and not after the fix', function (string $code, string $outcome) {
    expect(Hints::resultNotReturned($code))->toBe(DROPPED_MAIN_HINT)
        ->and(Hints::resultNotReturned(droppedWithFix($code)))->toBeNull()
        ->and(Hints::forNoValue(droppedWithFix($code)))->toBeNull();
})->with(droppedPrograms());

it('has the 22 real programs, 10 with no value and 12 with an unhandled rejection', function () {
    $outcomes = array_count_values(array_column(droppedPrograms(), 1));

    expect(count(droppedPrograms()))->toBe(22)
        ->and($outcomes)->toBe(['unhandled rejection' => 12, 'no value' => 10]);
});
