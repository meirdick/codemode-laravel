<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Setup;

use Dotenv\Parser\Parser;
use RuntimeException;
use Throwable;

/**
 * The env file of the app, for codemode:install. It reads and sets single
 * values and keeps every other byte, the line ends and the mode of the file.
 * A second set() with the same values does not write the file.
 *
 * It reads the file as the env loader of Laravel (phpdotenv) does: a line
 * inside a multi-line quoted value is not an entry, and a value that has
 * only a comment is empty.
 */
final class EnvFile
{
    public function __construct(public readonly string $path) {}

    public function exists(): bool
    {
        return is_file($this->path);
    }

    /**
     * The value of the last entry of $name, as the env loader reads it. Null
     * when no entry sets it, or when the loader cannot read the entry.
     */
    public function get(string $name): ?string
    {
        $entry = $this->lastEntry($this->read(), $name);

        return $entry === null ? null : $entry['value'];
    }

    /**
     * Sets each name to its value. In the last entry of a name, only the
     * value changes: the spaces, the quotes of other values and a comment
     * stay. A name with no entry gets a new line at the end.
     *
     * @param  array<string, string>  $values
     * @return list<string> the names whose line changed
     *
     * @throws RuntimeException when the file cannot be written
     */
    public function set(array $values): array
    {
        $text = $this->read();
        $eol = str_contains($text, "\r\n") ? "\r\n" : "\n";
        $changed = [];

        foreach ($values as $name => $value) {
            $entry = $this->lastEntry($text, $name);
            $written = self::quote($value);

            if ($entry !== null) {
                if ($entry['value'] === $value) {
                    continue;
                }
                [$start, $end] = $entry['span'];
                // A comment right after an empty value: keep a space before it.
                $after = substr($text, $end, 1) === '#' ? ' ' : '';
                $text = substr($text, 0, $start).$written.$after.substr($text, $end);
            } else {
                if ($text !== '' && ! str_ends_with($text, "\n") && ! str_ends_with($text, "\r")) {
                    $text .= $eol;
                }
                $text .= "{$name}={$written}{$eol}";
            }

            // The env loader must read the new value back.
            if (($this->lastEntry($text, $name)['value'] ?? null) !== $value) {
                throw new RuntimeException("Cannot set {$name} in {$this->path}: the env loader would not read the new value.");
            }
            $changed[] = $name;
        }

        if ($changed !== []) {
            $this->write($text);
        }

        return $changed;
    }

    private function read(): string
    {
        $text = @file_get_contents($this->path);
        if ($text === false) {
            throw new RuntimeException("Cannot read {$this->path}.");
        }

        return $text;
    }

    /**
     * Writes the whole file: first a new file in the same directory with
     * the mode of the old one, then a rename over it. A crash or a full disk
     * leaves the old file whole. The target of a symlink gets the new bytes,
     * and the link stays. When a rename cannot keep the owner, or cannot
     * replace the file (for example a file that a container mounts on its
     * own), it writes the file in place.
     */
    private function write(string $text): void
    {
        $target = (string) (realpath($this->path) ?: $this->path);
        clearstatcache(true, $target);

        if (! is_writable($target)) {
            throw new RuntimeException("Cannot write {$this->path}.");
        }

        $mode = fileperms($target) & 07777;
        $temp = @tempnam(dirname($target), '.env.codemode.');

        if ($temp !== false) {
            $renamed = dirname($temp) === dirname($target)
                && fileowner($temp) === fileowner($target)
                && filegroup($temp) === filegroup($target)
                && self::writeFile($temp, $text)
                && @chmod($temp, $mode)
                && @rename($temp, $target);

            if ($renamed) {
                return;
            }
            @unlink($temp);
        }

        if (@file_put_contents($target, $text, LOCK_EX) !== strlen($text)) {
            throw new RuntimeException("Cannot write {$this->path}.");
        }
    }

    private static function writeFile(string $path, string $text): bool
    {
        $handle = @fopen($path, 'wb');
        if ($handle === false) {
            return false;
        }
        $ok = @fwrite($handle, $text) === strlen($text) && @fflush($handle) && @fsync($handle);

        return fclose($handle) && $ok;
    }

    /**
     * The last entry of $name, as Dotenv\Parser\Lines finds the entries: a
     * line that opens a double-quoted value takes the lines up to the closing
     * quote. The entry has its value as the loader reads it (null when the
     * loader cannot read it) and the byte span of the value in $text.
     *
     * @return array{value: string|null, span: array{int, int}}|null
     */
    private function lastEntry(string $text, string $name): ?array
    {
        $lines = preg_split('/\r\n|\n|\r/', $text, -1, PREG_SPLIT_OFFSET_CAPTURE) ?: [];
        $found = null;
        $buffer = [];
        $multiline = false;

        foreach ($lines as [$line, $offset]) {
            $starts = ! $multiline && self::multilineStart($line);
            $multiline = $multiline || $starts;

            if ($multiline) {
                $buffer[] = [$line, $offset];

                if (! self::multilineStop($line, $starts)) {
                    continue;
                }
                $multiline = false;
            } else {
                $buffer = [[$line, $offset]];
            }

            // Only an entry whose first line holds the name is parsed.
            if (str_contains($buffer[0][0], $name)) {
                $found = self::entry($text, $buffer, $name) ?? $found;
            }
            $buffer = [];
        }

        return $found;
    }

    /**
     * @param  non-empty-list<array{string, int}>  $lines
     * @return array{value: string|null, span: array{int, int}}|null null when the entry does not set $name
     */
    private static function entry(string $text, array $lines, string $name): ?array
    {
        [$first, $start] = $lines[0];
        [$last, $lastOffset] = $lines[count($lines) - 1];
        $end = $lastOffset + strlen($last);

        if (preg_match('/^(?:\xEF\xBB\xBF)?[ \t]*(?:export[ \t]+)?'.preg_quote($name, '/').'[ \t]*=/', $first, $m) !== 1) {
            return null;
        }

        $valueStart = $start + strlen($m[0]);
        $raw = substr($text, $valueStart, $end - $valueStart);

        try {
            // The loader drops a UTF-8 BOM at the start of the file.
            $entry = implode("\n", array_column($lines, 0));
            $parsed = (new Parser)->parse(str_starts_with($entry, "\xEF\xBB\xBF") ? substr($entry, 3) : $entry);
            $value = count($parsed) === 1 ? $parsed[0]->getValue()->map(fn ($v) => $v->getChars())->getOrElse('') : null;
        } catch (Throwable) {
            $value = null;
        }

        return ['value' => $value, 'span' => self::valueSpan($raw, $valueStart)];
    }

    /**
     * The bytes of the value: after the spaces, a quoted string up to its
     * closing quote, or bare text up to a space or a #.
     *
     * @return array{int, int}
     */
    private static function valueSpan(string $raw, int $base): array
    {
        $lead = strspn($raw, " \t");
        $quote = $raw[$lead] ?? '';

        if ($quote === '"' || $quote === "'") {
            $i = $lead + 1;
            $length = strlen($raw);

            while ($i < $length && $raw[$i] !== $quote) {
                $i += $quote === '"' && $raw[$i] === '\\' ? 2 : 1;
            }

            return [$base + $lead, $base + min($i + 1, $length)];
        }

        return [$base + $lead, $base + $lead + strcspn($raw, " \t#", $lead)];
    }

    /** Dotenv\Parser\Lines::looksLikeMultilineStart() of phpdotenv 5. */
    private static function multilineStart(string $line): bool
    {
        $pos = strpos($line, '="');

        if ($pos === false) {
            return false;
        }

        $hash = strpos($line, '#');

        if ($hash !== false && $hash < $pos) {
            return false;
        }

        return ! self::multilineStop($line, true);
    }

    /** Dotenv\Parser\Lines::looksLikeMultilineStop() of phpdotenv 5. */
    private static function multilineStop(string $line, bool $started): bool
    {
        $count = preg_match_all('/(?<!\\\\)"/', str_replace('\\\\', '', $line));

        return $started ? $count > 1 : $count >= 1;
    }

    /** A value as a line holds it: bare when safe, else in single quotes. */
    private static function quote(string $value): string
    {
        if (preg_match('/^[A-Za-z0-9_.\/:@+=-]*$/', $value) === 1) {
            return $value;
        }
        if (! str_contains($value, "'")) {
            return "'{$value}'";
        }

        return '"'.addcslashes($value, '"\\').'"';
    }
}
