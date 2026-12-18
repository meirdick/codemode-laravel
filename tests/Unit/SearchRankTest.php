<?php

declare(strict_types=1);

use CodeMode\Laravel\Search\Bm25Rank;
use CodeMode\Laravel\Search\Tokens;
use CodeMode\Laravel\Search\ToolCard;
use CodeMode\Laravel\Search\VectorRank;
use CodeMode\Laravel\Search\WordRank;

require_once __DIR__.'/../Fixtures/search/catalog.php';

it('splits a snake case name the way search_tools does', function () {
    expect(Tokens::split('list_orders'))->toBe(['list', 'orders'])
        ->and(Tokens::split('Show OPEN orders!'))->toBe(['show', 'open', 'orders']);
});

it('scores an exact name the way search_tools does', function () {
    $tool = new ToolCard('list_orders', 'List orders, newest first.', ['status']);

    expect((new WordRank)->score(Tokens::split('list orders'), $tool))->toBe(8 + 4 + 4 + 2 + 2);
});

it('drops a query term that matches nothing', function () {
    $tools = [new ToolCard('list_orders', 'List orders.', [])];

    expect((new WordRank)->rank('warehouse aisle', $tools))->toBe([]);
});

it('ranks a closer name above a neighbour with bm25', function () {
    $tools = [
        new ToolCard('list_orders', 'List orders, newest first.', []),
        new ToolCard('list_order_items', 'List the line items of one order.', ['order_id']),
    ];
    $names = array_column((new Bm25Rank)->rank('list orders', $tools), 'name');

    expect($names[0])->toBe('list_orders');
});

it('adds a vector score to a word score', function () {
    $hybrid = VectorRank::hybrid(
        [['name' => 'a', 'score' => 0.0], ['name' => 'b', 'score' => 10.0]],
        [['name' => 'a', 'score' => 1.0], ['name' => 'b', 'score' => 0.0]],
    );

    expect(array_column($hybrid, 'name'))->toBe(['a', 'b']);
});

it('holds a labeled catalog of many tools', function () {
    $catalog = searchCatalog();
    $names = array_map(fn (ToolCard $tool): string => $tool->name, $catalog['tools']);

    expect($names)->toHaveCount(count(array_unique($names)))
        ->and(count($catalog['tools']))->toBeGreaterThan(60)
        ->and(count($catalog['queries']))->toBe(35);
    foreach ($catalog['queries'] as $query) {
        expect($names)->toContain($query['gold']);
    }
});

it('scores the schema JSON the way search_tools does', function () {
    $schema = [
        'type' => 'object',
        'properties' => ['placed_from' => ['type' => 'string', 'description' => 'Earliest placement date.']],
    ];
    $tool = new ToolCard('list_orders', 'List orders.', ['placed_from'], $schema);

    // laravel/mcp ToolSearch: 1 for a term in the JSON of the inputSchema, also in a property description.
    expect((new WordRank)->score(['earliest'], $tool))->toBe(1)
        ->and((new WordRank)->score(['object'], $tool))->toBe(1)
        ->and((new WordRank)->score(['earliest'], new ToolCard('list_orders', 'List orders.', ['placed_from'])))->toBe(0);
});

it('builds the schema text from the argument names when there is no input schema', function () {
    expect((new ToolCard('a', 'b', ['order_id']))->schemaText())->toBe('{"type":"object","properties":{"order_id":{}}}')
        ->and((new ToolCard('a', 'b'))->schemaText())->toBe('{"type":"object","properties":{}}');
});

it('refuses a vector list that does not match the tools', function () {
    $tools = [new ToolCard('a', 'x'), new ToolCard('b', 'y')];

    expect(fn () => (new VectorRank)->rank([1.0, 0.0], $tools, [[1.0, 0.0]]))->toThrow(InvalidArgumentException::class);
});

it('refuses vectors of different lengths', function () {
    expect(fn () => VectorRank::cosine([1.0, 0.0], [1.0]))->toThrow(InvalidArgumentException::class);
});

it('gives back a name of digits only as a string in a hybrid rank', function () {
    $hybrid = VectorRank::hybrid([['name' => '123', 'score' => 1.0]], [['name' => '123', 'score' => 1.0]]);

    expect($hybrid[0]['name'])->toBe('123');
});
