<?php

declare(strict_types=1);

namespace CodeMode\Laravel;

/**
 * A scan of a program's text for the hints (SPEC.md rule 14.27). It is not
 * a parser. It finds comments, strings, template literal text and regular
 * expression literals, and the bracket depth of each byte.
 *
 * $code has the length of the source. Comments, the contents of strings,
 * the text of template literals and the bodies of regular expressions are
 * spaces (line breaks stay). Quotes, backticks and the code of each ${...}
 * stay. So a scan of $code finds only code, and an offset in $code is the
 * same offset in the source.
 *
 * @internal
 */
final class SourceScan
{
    /** Words after which a / starts a regular expression. */
    private const BEFORE_REGEX = ['return', 'typeof', 'instanceof', 'in', 'of', 'new', 'delete', 'void', 'throw', 'case', 'do', 'else', 'await', 'yield'];

    /** @var list<int> the number of open brackets ((, [, {, ${) before each byte */
    public readonly array $depth;

    /** @var list<int> the offset of the innermost open bracket at each byte; -1 at depth 0 */
    public readonly array $open;

    /** @var array<int, int> the offset of the closing bracket for each opening bracket */
    public readonly array $close;

    /** @var array<int, int> the offset of the opening bracket for each closing bracket */
    public readonly array $opener;

    public readonly string $code;

    public function __construct(public readonly string $source)
    {
        $code = $source;
        $n = strlen($source);
        $depth = array_fill(0, $n + 1, 0);
        $open = array_fill(0, $n + 1, -1);
        $close = [];
        $opener = [];

        /** @var list<array{string, int}> $stack */
        $stack = [];
        $template = false;
        $prev = '';
        $word = '';

        $blank = function (int $from, int $to) use (&$code): void {
            for ($k = $from; $k < $to; $k++) {
                if ($code[$k] !== "\n") {
                    $code[$k] = ' ';
                }
            }
        };

        $i = 0;

        while ($i < $n) {
            $level = count($stack);
            $inner = $level === 0 ? -1 : $stack[$level - 1][1];
            $start = $i;
            $c = $source[$i];

            if ($template) {
                if ($c === '\\') {
                    $i = min($n, $i + 2);
                    $blank($start, $i);
                } elseif ($c === '`') {
                    $template = false;
                    $prev = ')';
                    $i++;
                } elseif ($c === '$' && ($source[$i + 1] ?? '') === '{') {
                    $stack[] = ['${', $i + 1];
                    $template = false;
                    $prev = '{';
                    $i += 2;
                } else {
                    $i++;
                    $blank($start, $i);
                }
            } elseif ($c === '/' && ($source[$i + 1] ?? '') === '/') {
                $end = strpos($source, "\n", $i);
                $i = $end === false ? $n : $end;
                $blank($start, $i);
            } elseif ($c === '/' && ($source[$i + 1] ?? '') === '*') {
                $end = strpos($source, '*/', $i + 2);
                $i = $end === false ? $n : $end + 2;
                $blank($start, $i);
            } elseif ($c === '"' || $c === "'") {
                $i++;

                while ($i < $n && $source[$i] !== $c && $source[$i] !== "\n") {
                    $i += $source[$i] === '\\' ? 2 : 1;
                }

                $i = min($n, $i);
                $blank($start + 1, $i);
                $i = min($n, $i + 1);
                $prev = ')';
            } elseif ($c === '`') {
                $template = true;
                $i++;
            } elseif ($c === '/' && $this->regexAllowed($prev, $word)) {
                $i = $this->regexEnd($source, $i);
                $blank($start + 1, $i);

                while ($i < $n && (ctype_alpha($source[$i]))) {
                    $i++;
                }

                $prev = ')';
            } elseif ($c === '(' || $c === '[' || $c === '{') {
                $stack[] = [$c, $i];
                $prev = $c;
                $i++;
            } elseif ($c === ')' || $c === ']' || $c === '}') {
                $top = array_pop($stack);

                if ($top !== null) {
                    $close[$top[1]] = $i;
                    $opener[$i] = $top[1];
                    $template = $top[0] === '${' && $c === '}';
                }

                $prev = $c;
                $i++;
            } elseif (ctype_alnum($c) || $c === '_' || $c === '$' || ord($c) >= 0x80) {
                while ($i < $n && (ctype_alnum($source[$i]) || $source[$i] === '_' || $source[$i] === '$' || ord($source[$i]) >= 0x80)) {
                    $i++;
                }

                $word = substr($source, $start, $i - $start);
                $prev = 'w';
            } else {
                if (! ctype_space($c)) {
                    $prev = $c;
                }

                $i++;
            }

            for ($k = $start; $k < $i; $k++) {
                $depth[$k] = $level;
                $open[$k] = $inner;
            }
        }

        $this->code = $code;
        $this->depth = $depth;
        $this->open = $open;
        $this->close = $close;
        $this->opener = $opener;
    }

    /**
     * The last code character before an offset that is not a space, or ''.
     */
    public function before(int $offset): string
    {
        for ($i = $offset - 1; $i >= 0; $i--) {
            if (! ctype_space($this->code[$i])) {
                return $this->code[$i];
            }
        }

        return '';
    }

    /**
     * The word that ends just before an offset (spaces skipped), or ''.
     */
    public function wordBefore(int $offset): string
    {
        return preg_match('/([A-Za-z_$][\w$]*)\s*$/D', substr($this->code, max(0, $offset - 64), min(64, $offset)), $m) === 1 ? $m[1] : '';
    }

    private function regexAllowed(string $prev, string $word): bool
    {
        if ($prev === 'w') {
            return in_array($word, self::BEFORE_REGEX, true);
        }

        return $prev === '' || str_contains('(,=:[!&|?{};+-*%<>~^', $prev);
    }

    private function regexEnd(string $source, int $i): int
    {
        $n = strlen($source);
        $class = false;

        for ($j = $i + 1; $j < $n; $j++) {
            $c = $source[$j];

            if ($c === '\\') {
                $j++;
            } elseif ($c === "\n") {
                return $j;
            } elseif ($c === '[') {
                $class = true;
            } elseif ($c === ']') {
                $class = false;
            } elseif ($c === '/' && ! $class) {
                return $j + 1;
            }
        }

        return $n;
    }
}
