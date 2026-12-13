<?php

declare(strict_types=1);

namespace CodeMode\Laravel;

use CodeMode\ErrorType;
use CodeMode\Json;
use CodeMode\Laravel\Bridge\ToolCall;
use CodeMode\RunError;
use CodeMode\RunResult;
use stdClass;

/**
 * Texts that help the model fix a program (SPEC.md rule 14.27). A hint
 * never changes a value. Hints come from a scan of the source text and the
 * run: the host has no JavaScript parser.
 *
 * A program error gets its hints after the runner's message, each after one
 * space. Host cuts the message to 4096 bytes and leaves out a hint that does
 * not fit in full. A run with
 * no value gets the "never called" hint or the "result not returned" hint
 * after the note of the envelope.
 */
final class Hints
{
    public const NULL_ARGUMENT = 'Leave out an optional argument instead of passing null.';

    public const TYPESCRIPT = 'Write plain JavaScript, not TypeScript.';

    public const UNHANDLED = 'Await each tool call or add .catch() to it.';

    /** The shape hint lists at most this many keys. */
    public const MAX_KEYS = 20;

    /** The shape hint cuts a longer key to this many bytes, with "...". */
    public const MAX_KEY_BYTES = 40;

    /**
     * The whole-result hint names a tool result in the result only when
     * its JSON has more bytes than this. In the chat-client trial, whole
     * results of 3533 to 13111 bytes were the fault; results of 196 to
     * 1702 bytes were answers.
     */
    public const WHOLE_RESULT_BYTES = 2048;

    /** The null-result hint names the last result of at most this many tools. */
    public const MAX_RESULT_SHAPES = 3;

    /** The null-result hint walks at most this many values of a tool result; above it, the result counts as one that holds null. */
    public const MAX_NULL_WALK = 100000;

    /** The shape hint describes nested arrays to this many levels. */
    public const MAX_SHAPE_LEVELS = 3;

    public const CHECK_FIELDS = 'Make sure that each field that the program reads exists.';

    /** The first sentence of the null-result hint for a top-level return that gave undefined. It takes the place of Envelope::NO_VALUE_NOTE. */
    public const RETURNED_UNDEFINED = 'The program returned undefined.';

    public const RETURN_PARTS = 'Return only the fields and numbers that the answer needs. Calculate counts and sums in the program.';

    /** The phrases of a TypeError about the shape of a value: V8, QuickJS and the interpreter. */
    public const SHAPE_PHRASES = ['not a function', 'not iterable', 'Cannot read properties of', 'cannot read property'];

    private function __construct() {}

    /**
     * The hints for a failed run, in the order of rule 14.27.
     *
     * @param  list<string>  $toolNames  the program names of definitions() of this run
     * @param  list<ToolCall>  $calls  the calls that reached the bridge
     * @param  array<string, string>  $otherTools  tools of the server outside the scope that execute_tools runs: program name => host name
     * @param  bool  $changesData  a tool of this run can change data (HostBridge::changesData())
     * @return list<string>
     */
    public static function forError(RunError $error, string $source, array $toolNames, array $calls, array $otherTools = [], bool $changesData = true): array
    {
        $hints = [...self::unknownTools($source, $toolNames, $otherTools), ...self::unknownKeys($calls, $error->message)];
        $pending = $error->type === ErrorType::Runtime ? self::pendingPromises($source) : [];

        if ($pending !== []) {
            // The tool result was never read: the shape hint would not help.
            array_push($hints, ...$pending);
        } elseif ($error->type === ErrorType::Runtime && str_contains($error->message, 'TypeError') && self::mentionsShape($error->message) && ! str_starts_with($error->message, 'TypeError: tools.')) {
            $shape = self::shape($calls, $error->message, $source);

            if ($shape !== null) {
                $hints[] = $shape;
            }
        }

        foreach ($calls as $call) {
            if ($call->nullForOptional) {
                $hints[] = self::NULL_ARGUMENT;
                break;
            }
        }

        if ($error->type === ErrorType::Syntax && self::looksLikeTypeScript($source)) {
            $hints[] = self::TYPESCRIPT;
        }

        if (str_starts_with($error->message, 'Unhandled rejection:')) {
            $notReturned = self::otherRejection($source) ? null : self::resultNotReturned($source);
            $hints[] = $notReturned ?? self::UNHANDLED;
        }

        $ran = self::callsThatRan($calls, $changesData);

        if ($ran !== null) {
            $hints[] = $ran;
        }

        return $hints;
    }

    /**
     * The hints for a run that gave a value or no value, after the note of
     * a run with no value: a tool promise that the program read without
     * await, argument keys that the schema does not list, and with the
     * result: a null that no tool gave (nullResult(), not with a
     * pending-promise hint) and a whole tool result in the result
     * (wholeResults()).
     *
     * @param  list<ToolCall>  $calls
     * @return list<string>
     */
    public static function forSuccess(string $source, array $calls, ?RunResult $result = null): array
    {
        $pending = self::pendingPromises($source);
        $hints = [...$pending, ...self::unknownKeys($calls)];

        if ($result === null || ! $result->ok) {
            return $hints;
        }

        $null = $pending === [] ? self::nullResult($result, $source, $calls) : null;
        $whole = self::wholeResults($result, $calls);

        return [...$hints, ...array_filter([$null, $whole], fn (?string $hint): bool => $hint !== null)];
    }

    /**
     * The hint for a null where a tool result had a value (rule 14.27). It
     * needs at least one call that ran (ToolCall::RAN), and one of:
     *
     * - The result is null (noValue false), and no tool null (toolNull())
     *   can be the cause: `The result is null, but no tool result was null.`
     * - noValue is true, the source has `return` at bracket depth 0, and no
     *   tool null can be the cause: RETURNED_UNDEFINED. Host puts this hint
     *   in place of the note of a run with no value.
     * - The result is an array or an object with null as an item or a value
     *   of its first level, and no value of a call that ran holds null at
     *   any depth: `The result holds null, but no tool result holds null.`
     *
     * Then: `Make sure that each field that the program reads exists.` and
     * `The last result of tools.<name> was <shape>.` (describe()) for the
     * last MAX_RESULT_SHAPES tools that ran, in the order of their last call.
     *
     * @param  list<ToolCall>  $calls
     */
    public static function nullResult(RunResult $result, string $source, array $calls): ?string
    {
        $ran = self::ran($calls);

        if (! $result->ok || $ran === []) {
            return null;
        }

        if ($result->value === null) {
            if ($result->noValue && ! self::topLevelReturn(new SourceScan($source))) {
                return null;
            }

            if (self::toolNull($ran, $source)) {
                return null;
            }

            $lead = $result->noValue ? self::RETURNED_UNDEFINED.' ' : 'The result is null, but no tool result was null. ';
        } elseif (self::firstLevelNull($result->value)) {
            foreach ($ran as $call) {
                if (self::holdsNull($call->value)) {
                    return null;
                }
            }

            $lead = 'The result holds null, but no tool result holds null. ';
        } else {
            return null;
        }

        $last = [];

        foreach ($ran as $call) {
            unset($last[$call->name]);
            $last[$call->name] = $call->value;
        }

        $shapes = [];

        foreach (array_slice($last, -self::MAX_RESULT_SHAPES, null, true) as $name => $value) {
            $shapes[] = "The last result of tools.{$name} was ".self::describe($value).'.';
        }

        return $lead.self::CHECK_FIELDS.' '.implode(' ', $shapes);
    }

    /**
     * The hint for a whole tool result in the result (rule 14.27). The
     * result, or an item or a value of its first level, is equal to the
     * value of a call that ran, and its JSON has more than
     * WHOLE_RESULT_BYTES bytes. Equal: the same JSON data; object keys in
     * any order, and numbers by value (1.0 and 1 are equal).
     *
     * `The result is the whole result of tools.<name> (<N> bytes).` for the
     * result itself (N: the bytes of the result JSON); else `The result
     * holds the whole result of tools.<name> (<N> bytes).`, with `whole
     * results of tools.a (N bytes) and tools.b (M bytes)` for more than one
     * result (N: the bytes of each item or value, added for one tool, and
     * `(<k> results, <N> bytes)` when one tool has k > 1 of them). Then
     * RETURN_PARTS. The first call in call order that is equal names the tool.
     *
     * @param  list<ToolCall>  $calls
     */
    public static function wholeResults(RunResult $result, array $calls): ?string
    {
        $ran = self::ran($calls);

        if (! $result->ok || $result->noValue || $ran === [] || $result->json === null) {
            return null;
        }

        $value = $result->value;

        if (strlen($result->json) > self::WHOLE_RESULT_BYTES && ($name = self::equalCall($value, $ran)) !== null) {
            return "The result is the whole result of tools.{$name} (".strlen($result->json).' bytes). '.self::RETURN_PARTS;
        }

        $members = $value instanceof stdClass ? get_object_vars($value) : (is_array($value) ? $value : []);
        $found = [];

        foreach ($members as $member) {
            if (! is_array($member) && ! $member instanceof stdClass && ! is_string($member)) {
                continue;
            }

            $bytes = strlen(Json::encode($member));

            if ($bytes > self::WHOLE_RESULT_BYTES && ($name = self::equalCall($member, $ran)) !== null) {
                $found[$name] = [($found[$name][0] ?? 0) + 1, ($found[$name][1] ?? 0) + $bytes];
            }
        }

        if ($found === []) {
            return null;
        }

        $list = [];
        $total = 0;

        foreach ($found as $name => [$count, $bytes]) {
            $list[] = "tools.{$name} (".($count === 1 ? '' : "{$count} results, ")."{$bytes} bytes)";
            $total += $count;
        }

        $last = array_pop($list);
        $names = $list === [] ? $last : implode(', ', $list).' and '.$last;

        return 'The result holds the whole '.($total === 1 ? 'result' : 'results')." of {$names}. ".self::RETURN_PARTS;
    }

    /**
     * `The program reads the result of tools.<x>() without await. Write
     * await tools.<x>(...).` for each tool whose call the source binds
     * without await and then reads.
     *
     * The scan finds `const|let|var <name> = tools.<x>(` and reads of
     * <name> after it: `<name>.<key>`, `<name>[`, `of <name>`, `...<name>`
     * or <name> as a value in an array or object literal that the program
     * returns, or a key or item of a binding that holds such a literal
     * (readsPending()). There is no hint
     * when <name> is declared more than once, is awaited, has `.then`,
     * `.catch` or `.finally`, is assigned again, or occurs in the call of
     * Promise.all, allSettled, race or any. A destructuring of the call
     * (`const { data } = tools.<x>(`) always gets the hint. A source that
     * declares its own binding named tools gets none.
     *
     * @return list<string>
     */
    public static function pendingPromises(string $source): array
    {
        $scan = new SourceScan($source);
        $code = $scan->code;

        if (! str_contains($code, 'tools') || self::declaresTools($code)) {
            return [];
        }

        preg_match_all('/(?<![\w$.])(?:const|let|var)\s+(?:([A-Za-z_$][\w$]*)|[{\[][^=;]*?[}\]])\s*=\s*tools\s*\??\.\s*([A-Za-z_$][\w$]*)\s*\(/', $code, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        $hints = [];

        foreach ($matches as $match) {
            $name = $match[1][0] ?? '';
            $tool = $match[2][0];

            if ($name !== '' && ! self::readsPending($scan, $name, $match[0][1] + strlen($match[0][0]))) {
                continue;
            }

            $hints[$tool] = "The program reads the result of tools.{$tool}() without await. Write await tools.{$tool}(...).";
        }

        return array_values($hints);
    }

    /**
     * `tools.<x> has no argument <k>. Its arguments are a, b, c.` for each
     * tool that got keys that its schema does not list (SchemaCheck::
     * unknownKeys()). The call still ran.
     *
     * A call that failed or was refused gets no hint when the error
     * message names each of its unknown keys: the tool said it already.
     *
     * @param  list<ToolCall>  $calls
     * @return list<string>
     */
    public static function unknownKeys(array $calls, ?string $message = null): array
    {
        $tools = [];

        foreach ($calls as $call) {
            if ($call->unknownKeys === [] || ($message !== null && $call->status !== ToolCall::RAN && self::namesEach($message, $call->unknownKeys))) {
                continue;
            }

            $tools[$call->name]['unknown'] = array_values(array_unique([...$tools[$call->name]['unknown'] ?? [], ...$call->unknownKeys]));
            $tools[$call->name]['known'] = $call->knownKeys;
        }

        $hints = [];

        foreach ($tools as $name => $keys) {
            $noun = count($keys['unknown']) === 1 ? 'argument' : 'arguments';
            $hints[] = "tools.{$name} has no {$noun} ".self::keyList($keys['unknown']).'. Its arguments are '.self::keyList($keys['known']).'.';
        }

        return $hints;
    }

    /**
     * The hint for a run with no value: the source defines exactly one
     * top-level function whose name occurs nowhere else. The host does not
     * call the function (rule 14.17).
     *
     * Top-level: at bracket depth 0, outside strings, template literal text
     * and comments, and at the start of a statement (`async function f(` or
     * `const|let|var f = async`). A function inside a call, an object or a
     * block does not count.
     */
    public static function neverCalled(string $source): ?string
    {
        $scan = new SourceScan($source);
        $names = [];

        foreach (['/\basync\s+function\b\s*\*?\s*([A-Za-z_$][\w$]*)\s*\(/', '/\b(?:const|let|var)\s+([A-Za-z_$][\w$]*)\s*=\s*async\b/'] as $pattern) {
            preg_match_all($pattern, $scan->code, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

            foreach ($matches as $match) {
                if ($scan->depth[$match[0][1]] === 0 && self::statementStart($scan, $match[0][1])) {
                    $names[] = $match[1][0];
                }
            }
        }

        if (count($names) !== 1) {
            return null;
        }

        $name = $names[0];

        if (preg_match_all('/(?<![\w$.])'.preg_quote($name, '/').'(?![\w$])/', $scan->code) !== 1) {
            return null;
        }

        return "The program defines {$name} but never calls it. End it with return await {$name}();";
    }

    /**
     * The hint for a run with no value: the "never called" hint or the
     * "result not returned" hint, or null. At most one of them applies.
     */
    public static function forNoValue(string $source): ?string
    {
        return self::neverCalled($source) ?? self::resultNotReturned($source);
    }

    /**
     * The hint for a program that calls its own async function and drops
     * the result. The host does not call the function (rule 14.17).
     *
     * All of these must hold, else there is no hint:
     *
     * - The source has no `return` at bracket depth 0.
     * - The last statement is a call at the top level (bracket depth 0,
     *   start of a statement, not the body of if, else, while, for, with
     *   or do) with no arguments: `<name>()`, `await <name>()`, or
     *   `<name>()` with `.then(...)`, `.catch(...)` or `.finally(...)`
     *   after it. Or it is an async function expression that the program
     *   calls at once: `(async () => { ... })()`, also with `await`.
     * - <name> is declared at the top level as async (`async function
     *   <name>(` or `const|let|var <name> = async`), and occurs in the code
     *   only in its declaration and in that call. Other async functions do
     *   not matter.
     * - The function has its own `return` with a value, or is an arrow
     *   function with an expression body. A `return` in a nested function
     *   does not count. Nor do `undefined`, `void ...` and
     *   `console.<x>(...)`.
     *
     * On an unhandled rejection, forError() also needs otherRejection() to
     * be false.
     */
    public static function resultNotReturned(string $source): ?string
    {
        $scan = new SourceScan($source);
        $code = $scan->code;

        if (self::topLevelReturn($scan)) {
            return null;
        }

        // The offset of the last code byte, after trailing spaces and semicolons.
        $last = strlen(rtrim($code, "; \t\n\r\0\x0B\f")) - 1;

        if ($last < 0 || $code[$last] !== ')') {
            return null;
        }

        $declared = self::topLevelAsync($scan);

        preg_match_all('/(?<![\w$.])(?:await\s+)?([A-Za-z_$][\w$]*)\s*\(/', $code, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        foreach ($matches as $match) {
            [$text, $offset] = $match[0];
            $name = $match[1][0];
            $open = $offset + strlen($text) - 1;

            if ($scan->depth[$offset] !== 0 || ! isset($declared[$name]) || self::callEnd($scan, $open) !== $last || ! self::statementStart($scan, $offset)) {
                continue;
            }

            // The hint names `<name>()`: a call with arguments gets no hint.
            // So does a call that is the body of if, else, while, for, with or do.
            if (preg_match('/\G\s*\)/', $code, $empty, 0, $open + 1) !== 1 || self::controlBody($scan, $offset)) {
                return null;
            }

            $count = preg_match_all('/(?<![\w$.])'.preg_quote($name, '/').'(?![\w$])/', $code);

            if ($count !== 2 || count($declared[$name]) !== 1 || ! self::returnsValue($scan, $declared[$name][0])) {
                return null;
            }

            return "The program calls {$name}() but does not return its result. Replace the last statement with return await {$name}();";
        }

        preg_match_all('/(?<![\w$.])(?:await\s+)?\(\s*async\b/', $code, $matches, PREG_OFFSET_CAPTURE);

        foreach ($matches[0] as [$text, $offset]) {
            $paren = $offset + strpos($text, '(');
            $close = $scan->close[$paren] ?? null;

            if ($scan->depth[$offset] !== 0 || ! in_array($scan->before($offset), ['', ';'], true) || $close === null) {
                continue;
            }

            if (preg_match('/\G\s*\(/', $code, $call, 0, $close + 1) !== 1 || ($scan->close[$close + strlen($call[0])] ?? null) !== $last) {
                continue;
            }

            // The async function must fill the parentheses: (async () => { ... }).
            $body = self::functionBody($scan, $offset + strlen($text));

            if ($body === null || ($body >= 0 && ($scan->close[$body] ?? null) !== self::lastBefore($scan, $close)) || ! self::returnsValue($scan, $offset + strlen($text) - 5)) {
                return null;
            }

            return 'The program calls an async function but does not return its result. Start the last statement with return.';
        }

        return null;
    }

    /**
     * The runner's message and the hints, each after one space (rule
     * 14.27). When a hint follows and the message does not end with `.`,
     * `!` or `?`, a `.` ends it first. The message is cut to 4096 bytes on a
     * UTF-8 character boundary (rule 7.8), and a hint that does not fit in
     * full is left out.
     *
     * @param  list<string>  $hints
     */
    public static function join(string $message, array $hints): string
    {
        $message = RunError::cut($message);
        $ended = $message === '' || preg_match('/[.!?]\z/', $message) === 1;

        foreach ($hints as $hint) {
            $add = ($ended ? '' : '.').' '.$hint;

            if (strlen($message) + strlen($add) <= RunError::MAX_MESSAGE_BYTES) {
                $message .= $add;
                $ended = true;
            }
        }

        return $message;
    }

    /**
     * `tools.<x> is not a tool. Similar tools: a, b, c.` for each name of the
     * source that is not in definitions() of this run. The scan skips
     * strings, template literal text and comments. A source that declares
     * its own binding named tools gets no such hint.
     *
     * A name of $otherTools (a tool of the server outside the scope, when
     * execute_tools is listed) gets `tools.<x> is not in code mode. Run
     * <host name> with execute_tools, not in a program.` instead.
     *
     * @param  list<string>  $toolNames
     * @param  array<string, string>  $otherTools  program name => host name
     * @return list<string>
     */
    public static function unknownTools(string $source, array $toolNames, array $otherTools = []): array
    {
        $code = (new SourceScan($source))->code;

        if (self::declaresTools($code)) {
            return [];
        }

        preg_match_all('/(?<![\w$.])tools\s*\??\.\s*([A-Za-z_$][\w$]*)/', $code, $matches);

        $hints = [];

        foreach (array_unique($matches[1]) as $name) {
            if (in_array($name, $toolNames, true)) {
                continue;
            }

            if (isset($otherTools[$name])) {
                $hints[] = "tools.{$name} is not in code mode. Run {$otherTools[$name]} with execute_tools, not in a program.";

                continue;
            }

            $similar = self::similar($name, $toolNames);

            $hints[] = "tools.{$name} is not a tool.".($similar === [] ? '' : ' Similar tools: '.implode(', ', $similar).'.');
        }

        return $hints;
    }

    /**
     * Up to 3 names of $toolNames that are close to $name.
     *
     * @param  list<string>  $toolNames
     * @return list<string>
     */
    public static function similar(string $name, array $toolNames): array
    {
        $needle = strtolower($name);
        $scores = [];

        foreach ($toolNames as $index => $candidate) {
            $other = strtolower($candidate);
            $distance = levenshtein($needle, $other);
            $contains = $needle !== '' && (str_contains($other, $needle) || str_contains($needle, $other));

            if ($contains || $distance <= max(2, intdiv(max(strlen($needle), strlen($other)), 2))) {
                $scores[] = [$contains ? min($distance, 1) : $distance, $index, $candidate];
            }
        }

        usort($scores, fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return array_slice(array_column($scores, 2), 0, 3);
    }

    /**
     * `The last tool result (tools.<name>) was …` from the last call that
     * reached the bridge before the error. Null when that call gave no
     * value (refused, failed or stopped).
     *
     * With the message and the source, it first looks for the object that
     * the program read: `In the last tool result (tools.<name>), <path> was
     * …`. The read comes from the message (`<a.b.c> is not a function`, `<a.b>
     * is not iterable`) or from a chain `<a>.<b>.<c>` in the source that
     * ends with the key of `reading '<c>'`. The path is found in the value
     * of the last call, also inside an object or the first item of an array
     * (at most 3 levels down). When the first key of the read is not in the
     * value, the text is the top-level one.
     *
     * @param  list<ToolCall>  $calls
     */
    public static function shape(array $calls, ?string $message = null, ?string $source = null): ?string
    {
        $last = $calls[count($calls) - 1] ?? null;

        if ($last === null || $last->status !== ToolCall::RAN) {
            return null;
        }

        if ($message !== null && $source !== null) {
            foreach (self::readPaths($message, $source) as $segments) {
                $found = self::find($last->value, $segments);

                if ($found !== null) {
                    return "In the last tool result (tools.{$last->name}), {$found[0]} was ".self::describe($found[1]).'.';
                }
            }
        }

        return "The last tool result (tools.{$last->name}) was ".self::describe($last->value).'.';
    }

    /**
     * The shape of a bridge value (rule 5.3), for the model. Nested arrays
     * are described to MAX_SHAPE_LEVELS levels, so the text stays short.
     */
    public static function describe(mixed $value, int $level = 0): string
    {
        if ($value instanceof stdClass || (is_array($value) && $value !== [] && ! array_is_list($value))) {
            return self::object($value);
        }

        if (is_array($value)) {
            $count = count($value);
            $text = "an array of {$count} ".($count === 1 ? 'item' : 'items');

            if ($count === 0 || $level >= self::MAX_SHAPE_LEVELS) {
                return $text;
            }

            $first = $value[0];

            return $first instanceof stdClass || (is_array($first) && $first !== [] && ! array_is_list($first))
                ? $text.' whose first item has '.self::keys($first)
                : $text.' whose first item is '.self::describe($first, $level + 1);
        }

        return match (true) {
            $value === null => 'null',
            is_string($value) => 'a string',
            is_bool($value) => 'a boolean',
            default => 'a number',
        };
    }

    /**
     * `These tool calls ran: a (1), b (3). Do not repeat calls that change
     * data.` The second sentence only when $changesData: a tool of this run
     * is not read-only.
     *
     * @param  list<ToolCall>  $calls
     */
    public static function callsThatRan(array $calls, bool $changesData = true): ?string
    {
        $counts = [];

        foreach ($calls as $call) {
            if ($call->status === ToolCall::RAN) {
                $counts[$call->name] = ($counts[$call->name] ?? 0) + 1;
            }
        }

        if ($counts === []) {
            return null;
        }

        $list = [];

        foreach ($counts as $name => $count) {
            $list[] = "{$name} ({$count})";
        }

        return 'These tool calls ran: '.implode(', ', $list).'.'.($changesData ? ' Do not repeat calls that change data.' : '');
    }

    /**
     * TypeScript syntax: a type after a parameter or a declared name,
     * `interface`, `type X =`, `as <Type>`. The scan skips strings, template
     * literal text and comments. A `name: Type` counts only in the
     * parameter list of a function, so object literals and the else branch
     * of a ternary do not count.
     */
    public static function looksLikeTypeScript(string $source): bool
    {
        $scan = new SourceScan($source);
        $code = $scan->code;
        $type = '(?:string|number|boolean|any|unknown|void|never|object|null|undefined|[A-Z][\w$]*|Record\s*<|Array\s*<|Promise\s*<|\{)';

        if (preg_match('/\b(?:const|let|var)\s+[A-Za-z_$][\w$]*\s*:\s*'.$type.'/', $code) === 1
            || preg_match('/(?:^|[;\n{}])\s*(?:export\s+)?interface\s+[A-Za-z_$][\w$]*\s*\{/', $code) === 1
            || preg_match('/(?:^|[;\n{}])\s*(?:export\s+)?type\s+[A-Za-z_$][\w$]*\s*(?:<[^>]*>)?\s*=/', $code) === 1
            || preg_match('/[\w$)\]]\s+as\s+(?:const\b|'.$type.')/', $code) === 1) {
            return true;
        }

        // A parameter with a type: (a: string, b?: number).
        preg_match_all('/[(,]\s*[A-Za-z_$][\w$]*\??\s*:\s*'.$type.'(?:\[\])?\s*[,)=]/', $code, $matches, PREG_OFFSET_CAPTURE);

        foreach ($matches[0] as [$text, $offset]) {
            $open = $scan->open[$offset + 1];

            if ($open >= 0 && $code[$open] === '(' && self::parameterList($scan, $open)) {
                return true;
            }
        }

        // A return type: function f(): Promise<X> { or (a): number =>.
        preg_match_all('/\)\s*:\s*(?:Promise\s*<|'.$type.')/', $code, $matches, PREG_OFFSET_CAPTURE);

        foreach ($matches[0] as [$text, $offset]) {
            $open = $scan->opener[$offset] ?? null;

            if ($open !== null && self::parameterList($scan, $open)) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when the ( at $open opens the parameter list of a function: after
     * `function`, `function name` or `async`, or before `=>` or a method
     * body, with an optional return type between.
     */
    private static function parameterList(SourceScan $scan, int $open): bool
    {
        $code = $scan->code;
        $before = substr($code, max(0, $open - 80), min(80, $open));

        if (preg_match('/(?:\bfunction\b\s*\*?\s*(?:[A-Za-z_$][\w$]*)?|\basync)\s*$/D', $before) === 1) {
            return true;
        }

        $close = $scan->close[$open] ?? null;

        if ($close === null) {
            return false;
        }

        $after = substr($code, $close + 1, 200);

        if (preg_match('/^\s*(?::[^;{}=()]*)?=>/', $after) === 1) {
            return true;
        }

        // A method in an object or a class: name(a: T) { ... }
        $word = $scan->wordBefore($open);

        return $word !== '' && ! in_array($word, ['if', 'for', 'while', 'switch', 'catch', 'with', 'return', 'typeof', 'await'], true)
            && ($scan->open[$open] < 0 || $code[$scan->open[$open]] === '{')
            && preg_match('/^\s*(?::[^;{}=()]*)?\{/', $after) === 1;
    }

    /**
     * True when the start of a statement is at $offset: the code before it
     * does not continue an expression.
     */
    private static function statementStart(SourceScan $scan, int $offset): bool
    {
        $before = $scan->before($offset);

        if ($before === '') {
            return true;
        }

        if (str_contains('=(,:?[!&|+-*/%<>~^.', $before)) {
            return false;
        }

        if (ctype_alnum($before) || $before === '_' || $before === '$') {
            return ! in_array($scan->wordBefore($offset), ['return', 'await', 'yield', 'typeof', 'void', 'new', 'delete', 'throw', 'in', 'of', 'instanceof', 'case', 'export', 'default', 'extends'], true);
        }

        return true;
    }

    /**
     * True when the statement at $offset is the body of an if, else, while,
     * for, with or do statement.
     */
    private static function controlBody(SourceScan $scan, int $offset): bool
    {
        if (in_array($scan->wordBefore($offset), ['else', 'do'], true)) {
            return true;
        }

        $before = self::lastBefore($scan, $offset);
        $open = $before >= 0 && $scan->code[$before] === ')' ? ($scan->opener[$before] ?? null) : null;

        return $open !== null && preg_match('/(?<![\w$.])(?:if|while|for(?:\s+await)?|with)\s*$/D', substr($scan->code, max(0, $open - 64), min(64, $open))) === 1;
    }

    /**
     * The async functions that the source declares at the top level: name
     * => the offsets of their `async` keyword. Async generators do not
     * count.
     *
     * @return array<string, list<int>>
     */
    private static function topLevelAsync(SourceScan $scan): array
    {
        $declared = [];

        foreach (['/\basync\s+function\b\s*(\*?)\s*([A-Za-z_$][\w$]*)\s*\(/', '/\b(?:const|let|var)\s+()([A-Za-z_$][\w$]*)\s*=\s*async\b/'] as $pattern) {
            preg_match_all($pattern, $scan->code, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

            foreach ($matches as $match) {
                [$text, $offset] = $match[0];

                if ($match[1][0] === '' && $scan->depth[$offset] === 0 && self::statementStart($scan, $offset)) {
                    $declared[$match[2][0]][] = str_starts_with($text, 'async') ? $offset : $offset + strlen($text) - 5;
                }
            }
        }

        return $declared;
    }

    /**
     * The offset of the last ) of a call whose argument list opens at
     * $open, after any `.then(...)`, `.catch(...)` or `.finally(...)`.
     */
    private static function callEnd(SourceScan $scan, int $open): ?int
    {
        $close = $scan->close[$open] ?? null;

        while ($close !== null && preg_match('/\G\s*\.\s*(?:then|catch|finally)\s*\(/', $scan->code, $match, 0, $close + 1) === 1) {
            $close = $scan->close[$close + strlen($match[0])] ?? null;
        }

        return $close;
    }

    /**
     * The { of the body of the function whose `async` keyword ends at
     * $offset; -1 for an arrow function with an expression body; null for
     * a generator or text that the scan cannot read. For an expression
     * body, $expression is the offset where the expression starts.
     */
    private static function functionBody(SourceScan $scan, int $offset, ?int &$expression = null): ?int
    {
        $code = $scan->code;

        if (preg_match('/\G\s*function\b\s*(\*?)\s*(?:[A-Za-z_$][\w$]*)?\s*\(/', $code, $match, 0, $offset) === 1) {
            $close = $match[1] === '' ? ($scan->close[$offset + strlen($match[0]) - 1] ?? null) : null;

            return $close !== null && preg_match('/\G\s*\{/', $code, $brace, 0, $close + 1) === 1 ? $close + strlen($brace[0]) : null;
        }

        if (preg_match('/\G\s*\(/', $code, $match, 0, $offset) === 1) {
            $close = $scan->close[$offset + strlen($match[0]) - 1] ?? null;
            $offset = $close === null ? null : $close + 1;
        } elseif (preg_match('/\G\s*[A-Za-z_$][\w$]*/', $code, $match, 0, $offset) === 1) {
            $offset += strlen($match[0]);
        } else {
            return null;
        }

        if ($offset === null || preg_match('/\G\s*=>\s*/', $code, $match, 0, $offset) !== 1) {
            return null;
        }

        $start = $offset + strlen($match[0]);
        $expression = $start;

        return ($code[$start] ?? '') === '{' ? $start : -1;
    }

    /**
     * True when the function whose `async` keyword is at $offset gives a
     * value: an expression body, or a `return <value>` of its own body. A
     * `return` in a nested function does not count. Nor do `undefined`,
     * `void ...` and `console.<x>(...)`, as a body or after `return`.
     */
    private static function returnsValue(SourceScan $scan, int $offset): bool
    {
        $body = self::functionBody($scan, $offset + 5, $expression);

        if ($body === -1) {
            return ! self::noValue($scan->code, $expression);
        }

        $end = $body === null ? null : ($scan->close[$body] ?? null);

        if ($end === null) {
            return false;
        }

        $code = $scan->code;

        preg_match_all('/(?<![\w$.])return(?![\w$])/', substr($code, $body, $end - $body), $matches, PREG_OFFSET_CAPTURE);

        /** @var array<int, bool> $own true when the bracket at the key is not inside a nested function */
        $own = [$body => true];

        foreach ($matches[0] as [, $at]) {
            $at += $body;

            // `return;`, `return }` and a line break after return give no value.
            if (preg_match('/\G[ \t]*[^\s;}]/', $code, $value, 0, $at + 6) !== 1 || self::noValue($code, $at + 6)) {
                continue;
            }

            // Walk out to the body or to a known bracket, then mark the path.
            $path = [];

            for ($open = $scan->open[$at]; ! isset($own[$open]) && $open >= 0; $open = $scan->open[$open]) {
                $path[] = $open;
            }

            $result = $own[$open] ?? false;

            foreach (array_reverse($path) as $open) {
                $result = $result && ! ($code[$open] === '{' && self::functionBrace($scan, $open));
                $own[$open] = $result;
            }

            if ($result) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when the expression at $offset gives undefined: `undefined`,
     * `void ...` or `console.<x>(...)`.
     */
    private static function noValue(string $code, int $offset): bool
    {
        return preg_match('/\G\s*(?:(?:undefined|void)(?![\w$])|console\s*\.)/', $code, $match, 0, $offset) === 1;
    }

    /**
     * True when the { at $offset opens the body of a function: after `=>`,
     * or after the ) of a parameter list.
     */
    private static function functionBrace(SourceScan $scan, int $offset): bool
    {
        $before = self::lastBefore($scan, $offset);

        if ($before < 0) {
            return false;
        }

        if ($scan->code[$before] === '>') {
            return $before > 0 && $scan->code[$before - 1] === '=';
        }

        $open = $scan->opener[$before] ?? null;

        return $scan->code[$before] === ')' && $open !== null && self::parameterList($scan, $open);
    }

    /**
     * The offset of the last code byte before $offset that is not a space,
     * or -1.
     */
    private static function lastBefore(SourceScan $scan, int $offset): int
    {
        for ($i = $offset - 1; $i >= 0; $i--) {
            if (! ctype_space($scan->code[$i])) {
                return $i;
            }
        }

        return -1;
    }

    /**
     * True when the unhandled rejection can come from another promise than
     * the dropped call: a `tools.` call or a `Promise` at any depth that is
     * not directly after `await`, or more than one `async` keyword. Then
     * the "result not returned" hint does not apply on that path.
     */
    private static function otherRejection(string $source): bool
    {
        $scan = new SourceScan($source);

        if (preg_match_all('/(?<![\w$.])async(?![\w$])/', $scan->code) > 1) {
            return true;
        }

        preg_match_all('/(?<![\w$.])(?:tools\s*\??\.|Promise(?![\w$]))/', $scan->code, $matches, PREG_OFFSET_CAPTURE);

        foreach ($matches[0] as [, $offset]) {
            if ($scan->wordBefore($offset) !== 'await') {
                return true;
            }
        }

        return false;
    }

    /**
     * True when the source reads <name> after $from, as pendingPromises()
     * describes, and does nothing that settles it.
     */
    private static function readsPending(SourceScan $scan, string $name, int $from): bool
    {
        if (self::settles($scan, $name, $from)) {
            return false;
        }

        $code = $scan->code;
        $q = preg_quote($name, '/');
        $id = '(?<![\w$.])'.$q.'(?![\w$])';

        if (preg_match('/'.$id.'\s*(?:\??\.\s*[A-Za-z_$#]|(?:\?\.)?\s*\[)|(?<![\w$.])of\s+'.$q.'(?![\w$])|\.\.\.\s*'.$q.'(?![\w$])/', $code, $read, 0, $from) === 1) {
            return true;
        }

        // A value in an array or object literal. The literal is a read when
        // the program returns it. When the program stores it in a binding,
        // the binding is a read only when the program reads a key or an item
        // of it and never settles it. Else the program may await it later.
        preg_match_all('/[:,\[{]\s*('.$q.')\s*[,}\]]/', $code, $values, PREG_OFFSET_CAPTURE, $from);

        foreach ($values[1] as [, $offset]) {
            $outer = -1;

            for ($b = $scan->open[$offset] ?? -1; $b >= 0 && ($code[$b] === '[' || $code[$b] === '{'); $b = $scan->open[$b] ?? -1) {
                $outer = $b;
            }

            if ($outer < 0) {
                continue;
            }

            if ($scan->wordBefore($outer) === 'return') {
                return true;
            }

            if (preg_match('/(?<![\w$.])(?:const|let|var)\s+([A-Za-z_$][\w$]*)\s*=\s*$/D', substr($code, max(0, $outer - 128), min(128, $outer)), $holder) === 1
                && ! self::settles($scan, $holder[1], $outer)
                && preg_match('/(?<![\w$.])'.preg_quote($holder[1], '/').'(?![\w$])\s*(?:\??\.\s*[A-Za-z_$#]|(?:\?\.)?\s*\[)/', $code, $read, 0, $scan->close[$outer] ?? $outer) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when the source has `return` at bracket depth 0, outside
     * strings, template literal text, regular expression literals and
     * comments.
     */
    private static function topLevelReturn(SourceScan $scan): bool
    {
        preg_match_all('/(?<![\w$.])return(?![\w$])/', $scan->code, $matches, PREG_OFFSET_CAPTURE);

        foreach ($matches[0] as [, $offset]) {
            if ($scan->depth[$offset] === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * The calls that ran and returned a value.
     *
     * @param  list<ToolCall>  $calls
     * @return list<ToolCall>
     */
    private static function ran(array $calls): array
    {
        return array_values(array_filter($calls, fn (ToolCall $call): bool => $call->status === ToolCall::RAN));
    }

    /**
     * True when a null of a tool result can be the null or the undefined of
     * the result: a call that ran returned null, or its value holds null as
     * an array item, or holds null as the value of a key that occurs in the
     * source as a whole word (not inside a longer name of letters, digits,
     * `_` and `$`). The source text is read as it is, strings included, so
     * `r["manager"]` and `const { manager } = r` count. Above MAX_NULL_WALK
     * values it gives true, so the hint does not apply.
     *
     * @param  list<ToolCall>  $ran
     */
    private static function toolNull(array $ran, string $source): bool
    {
        preg_match_all('/[\w$]+/', $source, $words);
        $words = array_flip($words[0]);
        $seen = 0;

        foreach ($ran as $call) {
            $stack = [$call->value];

            while ($stack !== []) {
                $node = array_pop($stack);

                if ($node === null) {
                    return true;
                }

                $list = is_array($node) && array_is_list($node);

                if ($node instanceof stdClass) {
                    $node = get_object_vars($node);
                }

                if (! is_array($node)) {
                    continue;
                }

                foreach ($node as $key => $item) {
                    if (++$seen > self::MAX_NULL_WALK) {
                        return true;
                    }

                    if ($item === null && ($list || self::namesKey($words, $source, (string) $key))) {
                        return true;
                    }

                    if (is_array($item) || $item instanceof stdClass) {
                        $stack[] = $item;
                    }
                }
            }
        }

        return false;
    }

    /**
     * True when $key occurs in the source as a whole word.
     *
     * @param  array<string, int>  $words  the words of the source ([\w$]+)
     */
    private static function namesKey(array $words, string $source, string $key): bool
    {
        if (preg_match('/\A[\w$]+\z/', $key) === 1) {
            return isset($words[$key]);
        }

        return $key === '' || preg_match('/(?<![\w$])'.preg_quote($key, '/').'(?![\w$])/', $source) === 1;
    }

    /**
     * True when an item of an array or a value of an object is null. Only
     * the first level counts.
     */
    private static function firstLevelNull(mixed $value): bool
    {
        if (! is_array($value) && ! $value instanceof stdClass) {
            return false;
        }

        return in_array(null, $value instanceof stdClass ? get_object_vars($value) : $value, true);
    }

    /**
     * True when the value is null or holds null at any depth. The walk has
     * no recursion, so a deep tool result cannot use up the stack. Above
     * MAX_NULL_WALK values it gives true, so the hint does not apply.
     */
    private static function holdsNull(mixed $value): bool
    {
        $stack = [$value];
        $seen = 0;

        while ($stack !== []) {
            $node = array_pop($stack);

            if ($node === null || ++$seen > self::MAX_NULL_WALK) {
                return true;
            }

            if ($node instanceof stdClass) {
                $node = get_object_vars($node);
            }

            if (is_array($node)) {
                foreach ($node as $item) {
                    $stack[] = $item;
                }
            }
        }

        return false;
    }

    /**
     * The name of the first call that ran whose value is equal to $value.
     *
     * @param  list<ToolCall>  $ran
     */
    private static function equalCall(mixed $value, array $ran): ?string
    {
        foreach ($ran as $call) {
            if (self::equal($value, $call->value)) {
                return $call->name;
            }
        }

        return null;
    }

    /**
     * True when $result (a value of the run result) and $tool (a tool
     * value) are the same JSON data: object keys in any order, numbers by
     * value. The recursion follows $result, which has at most 500 levels
     * (rule 5.5).
     */
    private static function equal(mixed $result, mixed $tool): bool
    {
        if (is_int($result) || is_float($result)) {
            return (is_int($tool) || is_float($tool)) && $result == $tool;
        }

        if (! is_array($result) && ! $result instanceof stdClass) {
            return $result === $tool;
        }

        if (! is_array($tool) && ! $tool instanceof stdClass) {
            return false;
        }

        if ((is_array($result) && array_is_list($result)) !== (is_array($tool) && array_is_list($tool))) {
            return false;
        }

        $items = $result instanceof stdClass ? get_object_vars($result) : $result;
        $other = $tool instanceof stdClass ? get_object_vars($tool) : $tool;

        if (count($items) !== count($other)) {
            return false;
        }

        foreach ($items as $key => $item) {
            if (! array_key_exists($key, $other) || ! self::equal($item, $other[$key])) {
                return false;
            }
        }

        return true;
    }

    /**
     * True when the message has each key as a whole word.
     *
     * @param  list<string>  $keys
     */
    private static function namesEach(string $message, array $keys): bool
    {
        foreach ($keys as $key) {
            if (preg_match('/(?<![\w$])'.preg_quote($key, '/').'(?![\w$])/', $message) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * True when <name> is declared more than once, is awaited, has `.then`,
     * `.catch` or `.finally`, is assigned again after $from, or occurs in
     * the call of Promise.all, allSettled, race or any.
     */
    private static function settles(SourceScan $scan, string $name, int $from): bool
    {
        $code = $scan->code;
        $q = preg_quote($name, '/');
        $id = '(?<![\w$.])'.$q.'(?![\w$])';

        if (preg_match_all('/(?<![\w$.])(?:const|let|var|function)\s+'.$q.'(?![\w$])/', $code) !== 1
            || preg_match('/(?<![\w$.])await\s+'.$q.'(?![\w$])|'.$id.'\s*\??\.\s*(?:then|catch|finally)(?![\w$])/', $code) === 1
            || preg_match('/'.$id.'\s*(?:[-+*\/%|&^]|\?\?|\|\||&&|\*\*)?=(?!=)/', $code, $assign, PREG_OFFSET_CAPTURE, $from) === 1) {
            return true;
        }

        preg_match_all('/(?<![\w$.])Promise\s*\.\s*(?:all|allSettled|race|any)\s*\(/', $code, $calls, PREG_OFFSET_CAPTURE);

        foreach ($calls[0] as [$text, $offset]) {
            $open = $offset + strlen($text) - 1;
            $close = $scan->close[$open] ?? strlen($code);

            if (preg_match('/'.$id.'/', substr($code, $open, $close - $open)) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The key paths that a TypeError read, after the first name: from the
     * message (`a.b.c is not a function` gives [b], `a.b is not iterable`
     * gives [b]), or from each chain of the source that ends with the key
     * of `reading '<key>'` (`o.customer.address.city` gives [customer,
     * address]).
     *
     * @return list<list<string>>
     */
    private static function readPaths(string $message, string $source): array
    {
        $chain = '[A-Za-z_$][\w$]*(?:\??\.[A-Za-z_$][\w$]*|\[\d+\])*';

        if (preg_match('/TypeError: ('.$chain.') is not (a function|iterable)/', $message, $match) === 1) {
            $segments = array_slice(self::segments($match[1]), 1);

            return [$match[2] === 'a function' ? array_slice($segments, 0, -1) : $segments];
        }

        if (preg_match("/(?:reading '([A-Za-z_\$][\w\$]*)'|cannot read property '([A-Za-z_\$][\w\$]*)')/", $message, $match) !== 1) {
            return [];
        }

        $key = preg_quote($match[1] !== '' ? $match[1] : $match[2], '/');
        $code = (new SourceScan($source))->code;

        preg_match_all('/(?<![\w$.])[A-Za-z_$][\w$]*((?:\s*\??\.\s*[A-Za-z_$][\w$]*|\s*\[\s*\d+\s*\])*)\s*\??\.\s*'.$key.'(?![\w$])/', $code, $matches);

        return array_values(array_unique(array_map(self::segments(...), $matches[1]), SORT_REGULAR));
    }

    /**
     * @return list<string>
     */
    private static function segments(string $chain): array
    {
        preg_match_all('/[A-Za-z_$][\w$]*|\d+/', $chain, $matches);

        return $matches[0];
    }

    /**
     * The path label and the value of the object that a read of $segments
     * reached in $value: the last value on the path that has the next key
     * missing, or the value at the end of the path. The path may start at
     * $value or at an object inside it (3 levels at most, the first item of
     * an array). Null when no place has the first key.
     *
     * @param  list<string>  $segments
     * @return array{string, mixed}|null
     */
    private static function find(mixed $value, array $segments): ?array
    {
        if ($segments === []) {
            return null;
        }

        $queue = [['', $value, 0]];
        $seen = 0;

        while ($queue !== [] && $seen++ < 200) {
            [$label, $node, $depth] = array_shift($queue);

            if (self::has($node, $segments[0])) {
                foreach ($segments as $segment) {
                    if (! self::has($node, $segment)) {
                        break;
                    }

                    $node = self::child($node, $segment);
                    $label = self::path($label, $segment, $node);
                }

                return [$label, $node];
            }

            if ($depth >= 3) {
                continue;
            }

            if (is_array($node) && array_is_list($node)) {
                if ($node !== []) {
                    $queue[] = [$label.'[0]', $node[0], $depth + 1];
                }

                continue;
            }

            if ($node instanceof stdClass || is_array($node)) {
                foreach ($node instanceof stdClass ? get_object_vars($node) : $node as $key => $child) {
                    $queue[] = [$label === '' ? (string) $key : "{$label}.{$key}", $child, $depth + 1];
                }
            }
        }

        return null;
    }

    private static function has(mixed $node, string $key): bool
    {
        if ($node instanceof stdClass) {
            return property_exists($node, $key);
        }

        if (! is_array($node) || $node === []) {
            return false;
        }

        return array_is_list($node) ? ctype_digit($key) && array_key_exists((int) $key, $node) : array_key_exists($key, $node);
    }

    private static function child(mixed $node, string $key): mixed
    {
        return $node instanceof stdClass ? $node->{$key} : $node[array_is_list($node) ? (int) $key : $key];
    }

    private static function path(string $label, string $key, mixed $value): string
    {
        return ctype_digit($key) ? "{$label}[{$key}]" : ($label === '' ? $key : "{$label}.{$key}");
    }

    /**
     * At most MAX_KEYS keys, each cut, with ", and N more".
     *
     * @param  list<string>  $keys
     */
    private static function keyList(array $keys): string
    {
        $more = count($keys) - self::MAX_KEYS;

        return implode(', ', array_map(self::cutKey(...), array_slice($keys, 0, self::MAX_KEYS))).($more > 0 ? ", and {$more} more" : '');
    }

    /**
     * True when the program declares its own binding named tools.
     */
    private static function declaresTools(string $code): bool
    {
        return preg_match('/\b(?:const|let|var|function|class)\s+tools\b/', $code) === 1
            || preg_match('/\b(?:const|let|var)\s*[{\[][^=;]*\btools\b[^=;]*[}\]]\s*=/', $code) === 1
            || preg_match('/\btools\s*=>/', $code) === 1
            || preg_match('/\bcatch\s*\(\s*tools\s*\)/', $code) === 1
            || preg_match('/\bfunction\b[^(]*\([^)]*\btools\b[^)]*\)/', $code) === 1
            || preg_match('/\(([^()]*)\btools\b([^()]*)\)\s*=>/', $code) === 1;
    }

    /**
     * A key of at most MAX_KEY_BYTES bytes, cut on a UTF-8 character
     * boundary. Tool data that the program did not return stays small.
     */
    private static function cutKey(int|string $key): string
    {
        $key = (string) $key;

        return strlen($key) <= self::MAX_KEY_BYTES ? $key : mb_strcut($key, 0, self::MAX_KEY_BYTES - 3, 'UTF-8').'...';
    }

    private static function mentionsShape(string $message): bool
    {
        foreach (self::SHAPE_PHRASES as $phrase) {
            if (str_contains($message, $phrase)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<array-key, mixed>|stdClass  $value
     */
    private static function object(array|stdClass $value): string
    {
        $keys = $value instanceof stdClass ? array_keys(get_object_vars($value)) : array_keys($value);

        return $keys === [] ? 'an object with no keys' : 'an object with '.self::keys($value);
    }

    /**
     * @param  array<array-key, mixed>|stdClass  $value
     */
    private static function keys(array|stdClass $value): string
    {
        $keys = array_map(self::cutKey(...), $value instanceof stdClass ? array_keys(get_object_vars($value)) : array_keys($value));

        if ($keys === []) {
            return 'no keys';
        }

        $more = count($keys) - self::MAX_KEYS;
        $list = implode(', ', array_slice($keys, 0, self::MAX_KEYS));

        return 'keys '.$list.($more > 0 ? ", and {$more} more" : '');
    }
}
