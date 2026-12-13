<?php

declare(strict_types=1);

namespace CodeMode\Laravel;

use InvalidArgumentException;
use Throwable;

/**
 * A bad value of a shared key of config('codemode') (SPEC.md rule 14.6).
 * The message names the config key, the bad value, and the env variable
 * when the published file reads the key from one. The manager turns it into
 * RunnerUnavailable(misconfigured).
 */
final class InvalidConfig extends InvalidArgumentException
{
    public function __construct(
        public readonly string $key,
        public readonly mixed $value,
        string $reason,
        ?Throwable $previous = null,
    ) {
        $env = Config::envFor($key);

        parent::__construct(
            "Config key codemode.{$key} ".self::show($value).' '.$reason.($env === null ? '' : " The published file reads it from {$env}."),
            0,
            $previous,
        );
    }

    /**
     * A value for the log: true stays true, a string is quoted, an array is
     * named by its type.
     */
    public static function show(mixed $value): string
    {
        $text = match (true) {
            $value === null => 'null',
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value) => (string) $value,
            is_float($value) => var_export($value, true),
            is_string($value) => '"'.(strlen($value) > 80 ? substr($value, 0, 80).'...' : $value).'"',
            default => get_debug_type($value),
        };

        return "(value {$text})";
    }
}
