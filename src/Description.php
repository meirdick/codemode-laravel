<?php

declare(strict_types=1);

namespace CodeMode\Laravel;

use CodeMode\Limits;
use CodeMode\Profile;
use CodeMode\ToolDefinition;
use CodeMode\Tools\Signatures;
use Throwable;

/**
 * The execute_code description (SPEC.md rules 14.28 to 14.30).
 *
 * The whole text is at most $bytes: description_bytes, else the default of
 * the host (defaultBytes()). When the signatures do not fit, the
 * builder first drops field descriptions, then enums of more than 20
 * values, and only then lists a tool by name: with search_tools, the list
 * ends with "and N more: use search_tools"; without it, each tool that does
 * not fit is listed by name and the first line of its description.
 */
final class Description
{
    public const OFF = 'Code mode is off on this server.';

    /** Rule 14.28, laravel/mcp: the program-name rule and the scope. */
    public const NAME_RULE = 'A tool that search_tools finds is tools.<its name with each character other than a letter, digit, _ or $ changed to _>. When two names collide, this description shows the name with _2, _3 and so on. Only the tools that this description names or counts can be called from a program.';

    public const NULL_LINE = 'Leave out an optional argument; do not pass null for it.';

    /** Rule 14.29: an enum with more values is written as its base type in the compact form. */
    public const MAX_ENUM_VALUES = 20;

    /** The longest first description line of a tool in the name list, in bytes. */
    public const MAX_FIRST_LINE_BYTES = 160;

    /** Room that the name list of laravel/mcp may take from signatures. */
    private const NAME_LIST_ROOM = 600;

    /**
     * Rule 14.29: the default budget when search_tools is listed (laravel/mcp).
     * The model can read the input schema of a tool that is listed by name
     * only with search_tools, but not its result type. A 15 KB description
     * made tools/list too long for a chat client.
     */
    public const DEFAULT_BYTES_WITH_SEARCH = 6144;

    /** Rule 14.29: the default budget without search_tools (laravel/ai). */
    public const DEFAULT_BYTES = 16384;

    /**
     * Rule 14.28: present only when a signature of the description returns
     * Promise<unknown>. Models guessed the field names of such results.
     */
    public const UNKNOWN_LINE = 'Promise<unknown> means that the tool declares no result shape. Do not guess field names. If you do not know them, first return JSON.stringify(<result>).slice(0, 500).';

    /** Q11: models returned whole tool results, and the gain of code mode was lost. */
    public const RETURN_LINE = 'Return only the fields and numbers that the answer needs, not whole tool results.';

    /** Q10: models called the names of the signatures as direct tools. */
    public const ONLY_IN_PROGRAM = 'The tools below exist only inside a program. You cannot call them directly';

    private const INTRO = <<<'TEXT'
        Run a JavaScript program that calls the tools below. Only the program's return value and its console lines come back to you. Tool results stay inside the program.

        - The program is the body of an async function. Use await at the top level and end it with return <answer>. The answer must be JSON data.
        - %s
        - Each tools.<name>() is async and takes one object: await tools.get_order({ id: 7 }).
        - %s
        - Use Promise.all for calls that do not depend on each other.
        - Leave out an optional argument; do not pass null for it.
        - A tool result is its structured content, else its text. A text that is a JSON object or array is parsed. Any other text result is a string.%s
        - A failed call rejects with an Error. Catch it when the program can go on. Tool calls that ran are not undone.
        - console.log() lines come back with the result.
        TEXT;

    private const EXAMPLE = <<<'TEXT'
        Example (list_orders and get_order are placeholders):
        ```js
        const orders = await tools.list_orders({ status: "open" });
        const details = await Promise.all(orders.map((order) => tools.get_order({ id: order.id })));
        console.log(`${details.length} open orders`);
        return details.reduce((sum, order) => sum + order.total, 0);
        ```
        TEXT;

    private int $bytes;

    /**
     * @param  int|null  $bytes  description_bytes, or null for the default of the host (defaultBytes())
     * @param  int|null  $maxSteps  the step limit of the runner in use, or null when it has none (rule 8.1)
     * @param  int|null  $memoryCapBytes  the fixed memory cap of the runner in use, when it cannot take max_memory_bytes (rule 8.6), else null
     */
    public function __construct(
        private Limits $limits = new Limits,
        private int $maxSourceBytes = 65536,
        ?int $bytes = null,
        private HostOptions $options = new HostOptions,
        private ?int $maxSteps = null,
        private ?int $memoryCapBytes = null,
    ) {
        $this->bytes = max(Config::MIN_DESCRIPTION_BYTES, $bytes ?? self::defaultBytes($options));
    }

    /**
     * The budget when description_bytes is not set (rule 14.29): 6144 bytes
     * when search_tools is listed (laravel/mcp), else 16384 bytes
     * (laravel/ai, where a tool listed by name only has no schema that the
     * model can read).
     */
    public static function defaultBytes(HostOptions $options): int
    {
        return $options->searchTools ? self::DEFAULT_BYTES_WITH_SEARCH : self::DEFAULT_BYTES;
    }

    /**
     * @param  list<ToolDefinition>  $tools  definitions() of the bridge, in catalog order
     */
    public function render(array $tools): string
    {
        if ($tools === []) {
            return $this->base()."\n\nTools: none that you can call now.";
        }

        // Steps 1 to 3: every signature, with less detail at each step.
        foreach ([[true, null], [false, null], [false, self::MAX_ENUM_VALUES]] as [$describeFields, $maxEnum]) {
            $methods = $this->methods($tools, new Signatures(describeOutput: true, describeFields: $describeFields, maxEnumValues: $maxEnum));

            if (! in_array(null, $methods, true)) {
                $text = $this->base(self::hasUnknown($methods)).$this->block($methods);

                if (strlen($text) <= $this->bytes) {
                    return $text;
                }
            }
        }

        // Step 4: signatures while they fit; the other tools by name. The
        // fit keeps room for the unknown-result line when a signature can
        // need it, and the line goes only when a signature that fits needs it.
        $text = $this->withNameList($this->base(self::hasUnknown($methods)), $tools, $methods, $typed);

        return self::hasUnknown($methods) && ! self::hasUnknown($typed)
            ? $this->base().substr($text, strlen($this->base(true)))
            : $text;
    }

    /**
     * The text before the signatures.
     *
     * @param  bool  $unknown  add UNKNOWN_LINE: a signature returns Promise<unknown>
     */
    public function base(bool $unknown = false): string
    {
        $parts = [sprintf(self::INTRO, self::RETURN_LINE, $this->onlyInProgram(), $unknown ? "\n- ".self::UNKNOWN_LINE : ''), $this->runtime(), $this->limitsLine(), self::EXAMPLE];

        if ($this->options->searchTools) {
            $parts[] = self::NAME_RULE;
        }

        return implode("\n\n", $parts);
    }

    /**
     * True when a signature returns Promise<unknown> (rule 14.33).
     *
     * @param  list<string|null>  $methods
     */
    private static function hasUnknown(array $methods): bool
    {
        foreach ($methods as $method) {
            if ($method !== null && str_ends_with($method, '): Promise<unknown>;')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<ToolDefinition>  $tools
     * @param  list<string|null>  $methods
     * @param  list<string>|null  $typed  set to the signatures that fit
     */
    private function withNameList(string $base, array $tools, array $methods, ?array &$typed = null): string
    {
        $room = $this->bytes - strlen($base);
        $reserve = strlen($this->nameList($tools, PHP_INT_MAX, true, true));

        for ($round = 0; $round < 8; $round++) {
            [$typed, $rest] = $this->fit($tools, $methods, $room - $reserve);

            if ($rest === []) {
                break;
            }

            $full = strlen($this->nameList($rest, PHP_INT_MAX, $typed !== []));
            $needed = max(strlen($this->nameList($rest, PHP_INT_MAX, $typed !== [], true)), $this->options->searchTools ? min($full, self::NAME_LIST_ROOM) : $full);

            if ($needed <= $reserve) {
                break;
            }

            $reserve = $needed;
        }

        $text = $base.($typed === [] ? '' : $this->block($typed));

        return $text.$this->nameList($rest, $this->bytes - strlen($text), $typed !== []);
    }

    /**
     * Signatures in catalog order while they fit in $room.
     *
     * @param  list<ToolDefinition>  $tools
     * @param  list<string|null>  $methods
     * @return array{list<string>, list<ToolDefinition>}
     */
    private function fit(array $tools, array $methods, int $room): array
    {
        $typed = [];
        $rest = [];
        $room -= strlen($this->block([]));

        foreach ($tools as $index => $tool) {
            $method = $methods[$index];
            $cost = $method === null ? PHP_INT_MAX : strlen($method) + 2;

            if ($cost <= $room) {
                $typed[] = $method;
                $room -= $cost;
            } else {
                $rest[] = $tool;
            }
        }

        return [$typed, $rest];
    }

    /**
     * The tools without a signature, as many as fit in $room.
     *
     * @param  list<ToolDefinition>  $tools
     * @param  bool  $minimal  only the count line
     */
    private function nameList(array $tools, int $room, bool $afterSignatures, bool $minimal = false): string
    {
        if ($tools === []) {
            return '';
        }

        $head = "\n\n".($afterSignatures ? 'More tools, with no signature here' : 'Tools, with no signature here');
        $count = count($tools);

        if ($this->options->searchTools) {
            $end = fn (int $more): string => $more === 0 ? '. Use search_tools to read their schemas.' : ($more === $count ? ": {$more} tools: use search_tools." : ", and {$more} more: use search_tools.");
            $text = $head.$end($count);

            if ($minimal) {
                return $text;
            }

            $names = '';

            foreach ($tools as $index => $tool) {
                $names .= ($names === '' ? ': ' : ', ').$tool->name;
                $candidate = $head.$names.$end($count - $index - 1);

                if (strlen($candidate) > $room) {
                    break;
                }

                $text = $candidate;
            }

            return $text;
        }

        $end = fn (int $more): string => $more === 0 ? '' : "\n- and {$more} more ".($more === 1 ? 'tool' : 'tools').' that do not fit in this description.';
        $text = $head.':'.$end($count);

        if ($minimal) {
            return $text;
        }

        $lines = '';

        foreach ($tools as $index => $tool) {
            $lines .= "\n- ".$this->firstLine($tool);
            $candidate = $head.':'.$lines.$end($count - $index - 1);

            if (strlen($candidate) > $room) {
                break;
            }

            $text = $candidate;
        }

        return $text;
    }

    /**
     * `name: first line of the description`, cut to MAX_FIRST_LINE_BYTES.
     */
    private function firstLine(ToolDefinition $tool): string
    {
        $line = trim((string) strtok(ltrim($tool->description)."\n", "\r\n"));

        if (strlen($line) > self::MAX_FIRST_LINE_BYTES) {
            $line = rtrim(mb_strcut($line, 0, self::MAX_FIRST_LINE_BYTES - 3, 'UTF-8')).'...';
        }

        return $line === '' ? $tool->name : "{$tool->name}: {$line}";
    }

    /**
     * @param  list<ToolDefinition>  $tools
     * @return list<string|null> null for a tool whose signature cannot be written
     */
    private function methods(array $tools, Signatures $signatures): array
    {
        return array_map(function (ToolDefinition $tool) use ($signatures): ?string {
            try {
                return $signatures->method($tool);
            } catch (Throwable $e) {
                report($e);

                return null;
            }
        }, $tools);
    }

    /**
     * @param  list<string>  $methods
     */
    private function block(array $methods): string
    {
        return "\n\nTools:\n```ts\n".(new Signatures)->declaration($methods).'```';
    }

    /**
     * `The tools below exist only inside a program. You cannot call them
     * directly.`, with `, except a, b and c` for the tools that are also
     * direct tools of the server or agent.
     */
    private function onlyInProgram(): string
    {
        $direct = array_values(array_unique($this->options->directTools));

        if ($direct === []) {
            return self::ONLY_IN_PROGRAM.'.';
        }

        $last = array_pop($direct);

        return self::ONLY_IN_PROGRAM.', except '.($direct === [] ? $last : implode(', ', $direct).' and '.$last).'.';
    }

    private function runtime(): string
    {
        return 'The runtime is strict-mode JavaScript, not Node.js and not a browser. The time zone is UTC. '
            .'These globals are not available: '.implode(', ', Profile::ABSENT_GLOBALS).'. '
            .'Do not use import, require, new Function, class, generators, yield, for await, async iterators, getters, setters, Symbol, Proxy, Reflect, WeakMap, WeakSet, WeakRef, tagged templates, BigInt or typed arrays. '
            .'new Date(text) takes ISO 8601 text, for example 2026-11-29T13:05:00Z. '
            .'Intl and the toLocale methods take only the locales '.implode(', ', Profile::LOCALES).'.';
    }

    private function limitsLine(): string
    {
        $seconds = rtrim(rtrim(number_format($this->limits->timeoutMs / 1000, 1, '.', ''), '0'), '.');

        return "Limits of one run: {$seconds} seconds (tool calls included), {$this->limits->maxToolCalls} tool calls, "
            .self::size($this->limits->maxOutputBytes).' of result and logs, '
            .self::size($this->memoryCapBytes ?? $this->limits->maxMemoryBytes).' of memory, '
            .($this->maxSteps === null ? '' : "{$this->maxSteps} steps (about one per operation), ")
            .'a program of at most '
            .self::size($this->maxSourceBytes).'.';
    }

    private static function size(int $bytes): string
    {
        return match (true) {
            $bytes % 1048576 === 0 => ($bytes / 1048576).' MB',
            $bytes % 1024 === 0 => ($bytes / 1024).' KB',
            default => "{$bytes} bytes",
        };
    }
}
