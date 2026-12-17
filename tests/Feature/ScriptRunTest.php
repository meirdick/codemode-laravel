<?php

declare(strict_types=1);

use CodeMode\Laravel\Host;
use CodeMode\Laravel\ProgramCheck;
use CodeMode\Laravel\Tests\Fixtures\ClosureBridge;

it('runs a saved program on a record and returns the value', function () {
    $bridge = new ClosureBridge([
        'get_order' => [['type' => 'object'], fn (array $args): array => ['id' => $args['id'], 'total' => 12]],
    ]);

    $result = app(Host::class)->run(
        'const row = await tools.get_order({ id: input.id }); return { total: row.total };',
        $bridge,
        ['id' => 7],
    );

    expect($result->ok)->toBeTrue()
        ->and($result->json)->toBe('{"total":12}');
});

it('reports a program that does not parse, an unsupported construct, and an unknown tool', function () {
    expect(ProgramCheck::faults('return {{{', [])[0])->toStartWith('SyntaxError:')
        ->and(ProgramCheck::faults('class Box {}', []))->toBe(['class is not available in this runtime.'])
        ->and(ProgramCheck::faults('return await tools.missing({});', ['get_order']))->toBe(['missing is not a tool of this bridge.'])
        ->and(ProgramCheck::faults('const name = "get_order"; return await tools[name]({});', ['get_order']))->toBe([]);
});
