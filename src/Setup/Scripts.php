<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Setup;

use RuntimeException;

/**
 * The vendor/bin scripts of the runner packages (SPEC.md rule 15.5). The
 * Laravel commands run a script as a child process. They do not copy what
 * the script does.
 */
class Scripts
{
    /** A script name: no path, no space. */
    public const NAME = '/^[A-Za-z0-9][A-Za-z0-9._-]*$/';

    public function __construct(public readonly string $binDir) {}

    public function path(string $name): string
    {
        return rtrim($this->binDir, '/').'/'.$name;
    }

    public function exists(string $name): bool
    {
        return preg_match(self::NAME, $name) === 1 && is_file($this->path($name));
    }

    /**
     * The command line of a script. A PHP script runs with the PHP binary of
     * this process, not the `php` of PATH.
     *
     * @param  list<string>  $args
     * @return list<string>
     *
     * @throws RuntimeException when the script is not in the bin dir
     */
    public function command(string $name, array $args = []): array
    {
        if (! $this->exists($name)) {
            throw new RuntimeException("The script {$this->path($name)} does not exist. Run composer install.");
        }
        $path = $this->path($name);

        return self::isPhp($path) ? [PHP_BINARY, $path, ...$args] : [$path, ...$args];
    }

    private static function isPhp(string $path): bool
    {
        $head = (string) @file_get_contents($path, false, null, 0, 256);
        $first = strtok($head, "\n");

        return str_starts_with($head, '<?php')
            || (is_string($first) && str_starts_with($first, '#!') && preg_match('/\bphp\d*(\s|$)/', $first) === 1);
    }
}
