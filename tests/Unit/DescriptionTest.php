<?php

declare(strict_types=1);

use CodeMode\Laravel\Description;
use CodeMode\Laravel\Host;
use CodeMode\Laravel\HostOptions;
use CodeMode\Limits;
use CodeMode\Profile;
use CodeMode\ToolDefinition;

/**
 * @return list<ToolDefinition>
 */
function catalog(int $count, int $enumValues = 3): array
{
    $tools = [];

    for ($i = 1; $i <= $count; $i++) {
        $tools[] = new ToolDefinition(
            "tool_{$i}",
            "Tool number {$i} reads orders of the shop.\nSecond line of tool {$i}.",
            [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer', 'description' => "The order id of tool {$i}, a positive whole number."],
                    'status' => ['type' => 'string', 'enum' => array_map(fn (int $n) => "status_{$n}", range(1, $enumValues)), 'description' => 'The status filter.'],
                ],
                'required' => ['id'],
            ],
            ['type' => 'object', 'properties' => ['total' => ['type' => 'number', 'description' => 'The total.']]],
        );
    }

    return $tools;
}

dataset('budgets', [4096, 6144, 16384]);
dataset('sizes', [5, 50, 500]);
dataset('hosts', ['mcp' => [HostOptions::mcp()], 'ai' => [HostOptions::ai()]]);

it('stays within the byte budget', function (int $bytes, int $count, HostOptions $options) {
    $text = (new Description(new Limits, 65536, $bytes, $options))->render(catalog($count));

    expect(strlen($text))->toBeLessThanOrEqual($bytes)
        ->and($text)->toContain('Promise.all')
        ->and(mb_check_encoding($text, 'UTF-8'))->toBeTrue();
})->with('budgets')->with('sizes')->with('hosts');

it('keeps a 5000-value enum and 300 tools within the default budget', function () {
    $tools = [...catalog(1, 5000), ...catalog(300)];
    $text = (new Description(bytes: 16384, options: HostOptions::mcp()))->render($tools);

    expect(strlen($text))->toBeLessThanOrEqual(16384)
        ->and($text)->not->toContain('status_4999');
});

it('raises a budget below 4096 to 4096', function () {
    expect(strlen((new Description(bytes: 100))->render(catalog(500))))->toBeLessThanOrEqual(4096)
        ->and(strlen((new Description(bytes: 100))->render(catalog(500))))->toBeGreaterThan(3000);
});

it('holds the parts of rule 14.28', function () {
    $text = (new Description(new Limits(timeoutMs: 5000, maxToolCalls: 20), 65536, 16384))->render(catalog(2));

    expect($text)->toContain('end it with return <answer>')
        ->toContain('is async and takes one object')
        ->toContain('Use Promise.all for calls that do not depend on each other.')
        ->toContain('Leave out an optional argument; do not pass null for it.')
        ->toContain('Any other text result is a string.')
        ->toContain(implode(', ', Profile::ABSENT_GLOBALS))
        ->toContain('Limits of one run: 5 seconds (tool calls included), 20 tool calls, 64 KB of result and logs, 64 MB of memory, a program of at most 64 KB.')
        ->toContain('Example')
        ->toContain('declare const tools: {')
        ->toContain('tool_1(input: {')
        ->not->toContain('cheaper')
        ->not->toContain('search_tools');
});

it('holds the name rule and the scope in laravel/mcp', function () {
    $text = (new Description(options: HostOptions::mcp()))->render(catalog(2));

    expect($text)->toContain('A tool that search_tools finds is tools.<its name with each character other than a letter, digit, _ or $ changed to _>. When two names collide, this description shows the name with _2, _3 and so on. Only the tools that this description names or counts can be called from a program.')
        ->not->toContain('cheaper');
});

it('drops field descriptions first, then enums of more than 20 values, and only then lists a tool by name', function () {
    $tools = catalog(12, 30);
    $full = (new Description(bytes: 1_000_000))->render($tools);

    expect($full)->toContain('The order id of tool 1')->toContain('status_30');

    $sizes = [];

    foreach ([strlen($full) - 1] as $bytes) {
        $sizes[$bytes] = (new Description(bytes: $bytes))->render($tools);
    }

    // Step 2: no field descriptions, enums whole, every signature.
    $step2 = $sizes[strlen($full) - 1];
    expect($step2)->not->toContain('The order id of tool')->toContain('status_30')->toContain('tool_12(input');

    // Step 3: enums of more than 20 values are their base type.
    $step3 = (new Description(bytes: strlen($step2) - 1))->render($tools);
    expect($step3)->not->toContain('status_30')->toContain('status?: string;')->toContain('tool_12(input');

    // Step 4: some tools by name; the signatures that stay are the compact ones.
    $step4 = (new Description(bytes: strlen($step3) - 1))->render($tools);
    expect($step4)->toContain('More tools, with no signature here')
        ->not->toContain('status_30')
        ->and(strlen($step4))->toBeLessThan(strlen($step3));
});

it('ends the laravel/mcp name list with "and N more: use search_tools"', function () {
    $text = (new Description(bytes: 4096, options: HostOptions::mcp()))->render(catalog(500));

    expect($text)->toMatch('/, and \d+ more: use search_tools\.$/')
        ->and(strlen($text))->toBeLessThanOrEqual(4096);
});

it('lists a tool that does not fit by name and the first line of its description in laravel/ai', function () {
    $text = (new Description(bytes: 6144, options: HostOptions::ai()))->render(catalog(50));

    expect($text)->toContain('- tool_50: Tool number 50 reads orders of the shop.')
        ->not->toContain('Second line of tool 50')
        ->not->toContain('search_tools');
});

it('lists every tool name of 50 within 16384 bytes in laravel/ai', function () {
    $text = (new Description(bytes: 16384, options: HostOptions::ai()))->render(catalog(50));

    for ($i = 1; $i <= 50; $i++) {
        expect($text)->toContain("tool_{$i}");
    }
});

it('says when there are no tools', function () {
    expect((new Description)->render([]))->toEndWith('Tools: none that you can call now.');
});

it('builds the description from the config through the host', function () {
    config()->set('codemode.limits.max_tool_calls', 7);
    config()->set('codemode.description_bytes', 4096);

    $text = app(Host::class)->description(catalog(100), HostOptions::mcp());

    expect($text)->toContain('7 tool calls')
        ->and(strlen($text))->toBeLessThanOrEqual(4096);
});

it('uses the defaults for the text when the config is not valid', function () {
    config()->set('codemode.limits.max_tool_calls', 'many');

    expect(app(Host::class)->description(catalog(1)))->toContain('50 tool calls');
});

it('names every construct of rule 13.3 that is outside the profile', function () {
    $text = (new Description)->render([]);

    foreach (['class', 'generators', 'yield', 'for await', 'async iterators', 'getters', 'setters', 'Symbol', 'Proxy', 'Reflect', 'WeakMap', 'WeakSet', 'WeakRef', 'tagged templates', 'BigInt', 'typed arrays'] as $construct) {
        expect($text)->toContain($construct);
    }
});

// Q10, Q11, Q4a: the tool names exist only inside a program, the answer
// holds only what it needs, and the step limit of the runner in use.

it('says that the tools exist only inside a program and names the direct ones', function () {
    expect((new Description)->render(catalog(2)))
        ->toContain("\n- The tools below exist only inside a program. You cannot call them directly.\n");

    expect((new Description(options: new HostOptions(directTools: ['tool_2'])))->render(catalog(2)))
        ->toContain("\n- The tools below exist only inside a program. You cannot call them directly, except tool_2.\n");

    expect((new Description(options: new HostOptions(directTools: ['tool_1', 'tool_2', 'tool-3'])))->render(catalog(2)))
        ->toContain('You cannot call them directly, except tool_1, tool_2 and tool-3.');
});

it('asks for only the fields and numbers that the answer needs', function () {
    expect((new Description)->render(catalog(1)))
        ->toContain("\n- Return only the fields and numbers that the answer needs, not whole tool results.\n");
});

it('names the step limit when the runner in use has one', function () {
    expect((new Description(maxSteps: 250000))->render([]))
        ->toContain('Limits of one run: 10 seconds (tool calls included), 50 tool calls, 64 KB of result and logs, 64 MB of memory, 250000 steps (about one per operation), a program of at most 64 KB.');

    // Through the host: the interpreter block of the config.
    expect(app(Host::class)->description([]))->toContain('64 MB of memory, 1000000 steps (about one per operation), a program');

    config()->set('codemode.runners.interpreter.max_steps', 5000);
    expect(app(Host::class)->description([]))->toContain(', 5000 steps (about one per operation),');

    // A block without max_steps: the default of the interpreter runner.
    config()->set('codemode.runners.interpreter', ['driver' => 'interpreter']);
    expect(app(Host::class)->description([]))->toContain(', 10000000 steps (about one per operation),');

    // A runner with no step limit.
    config()->set('codemode.default', 'process');
    expect(app(Host::class)->description([]))->not->toContain('steps');
});

it('names the memory cap that the runner enforces: 128 MB on workerd and Cloudflare', function (string $driver, string $memory) {
    config()->set('codemode.default', $driver);

    // max_memory_bytes is 64 MB; the workerd and Cloudflare runners cannot take a lower cap than 128 MB.
    expect(app(Host::class)->description([]))->toContain("64 KB of result and logs, {$memory} of memory, a program");
})->with([
    'cloudflare' => ['cloudflare', '128 MB'],
    'workerd' => ['workerd', '128 MB'],
    'process' => ['process', '64 MB'],
]);

it('names the memory cap of a block by its driver, not its name', function () {
    config()->set('codemode.runners.edge', ['driver' => 'cloudflare']);
    config()->set('codemode.default', 'edge');

    expect(app(Host::class)->description([]))->toContain(', 128 MB of memory,');
});

// Fault A of the chat-client trial: a 15 KB description made tools/list too
// long for a client. Each host has its own default of description_bytes
// (rule 14.29). laravel/mcp lists search_tools, so a tool that is listed by
// name only still has a schema that the model can read. laravel/ai has no
// search_tools, so it keeps the larger default.

it('has a default budget of 6144 bytes when search_tools is listed and 16384 bytes when it is not (14.29)', function () {
    $mcp = (new Description(options: HostOptions::mcp()))->render(catalog(50));
    $ai = (new Description(options: HostOptions::ai()))->render(catalog(50));

    expect(Description::DEFAULT_BYTES)->toBe(16384)
        ->and(Description::DEFAULT_BYTES_WITH_SEARCH)->toBe(6144)
        ->and(strlen($mcp))->toBeLessThanOrEqual(6144)
        ->and(strlen($mcp))->toBeGreaterThan(5000)
        ->and(strlen($ai))->toBeGreaterThan(6144)
        ->and(strlen($ai))->toBeLessThanOrEqual(16384);
});

it('uses the default of the host when description_bytes is not set, and the set value for both hosts', function () {
    config()->set('codemode.description_bytes', null);

    expect(strlen(app(Host::class)->description(catalog(50), HostOptions::mcp())))->toBeLessThanOrEqual(6144)
        ->and(strlen(app(Host::class)->description(catalog(50), HostOptions::ai())))->toBeGreaterThan(6144);

    config()->set('codemode.description_bytes', 16384);

    expect(strlen(app(Host::class)->description(catalog(50), HostOptions::mcp())))->toBeGreaterThan(6144)
        ->toBeLessThanOrEqual(16384);

    config()->set('codemode.description_bytes', 4096);

    expect(strlen(app(Host::class)->description(catalog(50), HostOptions::ai())))->toBeLessThanOrEqual(4096);
});

// Fault B2: a tool with no output schema returns Promise<unknown> (rule
// 14.33). Models guessed field names of such results. One line tells them
// what to do, only when a signature of the description has Promise<unknown>.

/**
 * @return list<ToolDefinition>
 */
function untypedCatalog(int $count, int $properties = 2): array
{
    return array_map(fn (ToolDefinition $tool): ToolDefinition => new ToolDefinition(
        $tool->name,
        $tool->description,
        [...$tool->inputSchema, 'properties' => array_fill_keys(array_map(fn (int $n) => "field_{$n}", range(1, $properties)), ['type' => 'string'])],
        null,
    ), catalog($count));
}

it('has the unknown-result line only when a signature of the description returns Promise<unknown> (14.28)', function () {
    $typed = (new Description)->render(catalog(3));
    $untyped = (new Description)->render(untypedCatalog(1));
    $mixed = (new Description)->render([...catalog(2), ...untypedCatalog(1)]);

    expect($typed)->not->toContain('Promise<unknown>')->not->toContain(Description::UNKNOWN_LINE)
        ->and($untyped)->toContain('): Promise<unknown>;')->toContain("\n- ".Description::UNKNOWN_LINE."\n")
        ->and($mixed)->toContain("\n- ".Description::UNKNOWN_LINE."\n")
        ->and((new Description)->render([]))->not->toContain(Description::UNKNOWN_LINE);
});

it('gives advice in the unknown-result line that works for each kind of result (14.28)', function () {
    expect(Description::UNKNOWN_LINE)->toBe('Promise<unknown> means that the tool declares no result shape. Do not guess field names. If you do not know them, first return JSON.stringify(<result>).slice(0, 500).');
});

it('has no unknown-result line when the only tool with no output schema is listed by name only (14.28, 14.29)', function (HostOptions $options) {
    // The untyped tool has 400 fields: its signature cannot fit in 6144 bytes.
    $tools = [...catalog(3), ...untypedCatalog(1, 400)];
    $text = (new Description(bytes: 6144, options: $options))->render($tools);

    expect($text)->toContain('tool_1(input')
        ->not->toContain('Promise<unknown>')
        ->not->toContain(Description::UNKNOWN_LINE)
        ->and(strlen($text))->toBeLessThanOrEqual(6144);
})->with('hosts');

it('keeps the unknown-result line within the byte budget', function (int $bytes, int $count, HostOptions $options) {
    $text = (new Description(new Limits, 65536, $bytes, $options))->render(untypedCatalog($count));

    expect(strlen($text))->toBeLessThanOrEqual($bytes)
        ->and(str_contains($text, Description::UNKNOWN_LINE))->toBe(str_contains($text, '): Promise<unknown>;'));
})->with('budgets')->with('sizes')->with('hosts');
