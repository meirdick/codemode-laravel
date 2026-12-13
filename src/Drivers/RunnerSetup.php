<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Drivers;

use CodeMode\Laravel\Config;
use Illuminate\Support\Env;

/**
 * Is a runner block set up (SPEC.md rule 14.32)? codemode:runners does not
 * run a block that is not set up, unless it is the default runner or --all
 * is given. So the check of a block that nobody set up makes no connect.
 *
 * - workerd: set up when the block has a token, or a URL that is not the
 *   default URL, or when the env name of its URL or token has a value (the
 *   env file or the process env). The default URL alone does not count: it
 *   is also the default port of `wrangler dev`.
 * - cloudflare: set up when the block has a URL or a token.
 * - process: set up when the block names a binary, or when the engine that
 *   codemode-engine-install writes is there.
 * - interpreter, sandbox and a driver of another package: always set up.
 */
final class RunnerSetup
{
    /** The runner class of codemode/runner-process. A string: this package does not depend on it. */
    public const PROCESS_RUNNER = 'CodeMode\\Process\\ProcessRunner';

    /** The default URL of the workerd block. */
    public const WORKERD_DEFAULT_URL = Config::DEFAULTS['runners']['workerd']['url'];

    private function __construct() {}

    /**
     * The next step when the block is not set up, else null.
     *
     * @param  string  $driver  the driver of the block
     * @param  string  $name  the block name
     * @param  array<string, mixed>  $block  the block, with blank values restored
     */
    public static function missing(string $driver, string $name, array $block): ?string
    {
        $setUp = match ($driver) {
            'workerd' => self::workerd($name, $block),
            'cloudflare' => self::has($block, 'url') || self::has($block, 'token'),
            'process' => self::process($block),
            default => true,
        };

        return $setUp ? null : "php artisan codemode:install {$driver}";
    }

    /** @param  array<string, mixed>  $block */
    private static function workerd(string $name, array $block): bool
    {
        if (self::has($block, 'token')) {
            return true;
        }

        if (self::has($block, 'url') && $block['url'] !== self::WORKERD_DEFAULT_URL) {
            return true;
        }

        foreach (['url', 'token'] as $key) {
            $env = Config::envFor("runners.{$name}.{$key}");
            $value = $env !== null ? Env::get($env) : null;

            if (is_string($value) && $value !== '') {
                return true;
            }
        }

        return false;
    }

    /** @param  array<string, mixed>  $block */
    private static function process(array $block): bool
    {
        $class = self::PROCESS_RUNNER;

        if (self::has($block, 'binary') || ! class_exists($class) || ! method_exists($class, 'defaultBinary')) {
            return true;
        }

        $engine = (string) $class::defaultBinary();
        clearstatcache(true, $engine);

        return is_file($engine) && is_executable($engine);
    }

    /** @param  array<string, mixed>  $block */
    private static function has(array $block, string $key): bool
    {
        return isset($block[$key]) && $block[$key] !== '';
    }
}
