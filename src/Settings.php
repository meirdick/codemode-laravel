<?php

declare(strict_types=1);

namespace CodeMode\Laravel;

use CodeMode\BooleanSetting;
use CodeMode\Limits;
use InvalidArgumentException;

/**
 * The shared keys of config('codemode'), checked (SPEC.md rule 14.6).
 * The runner blocks stay raw: each factory checks its own block.
 */
final readonly class Settings
{
    public const TOP_KEYS = ['enabled', 'default', 'limits', 'description_bytes', 'hints', 'fixes', 'runners'];

    public const LIMIT_KEYS = ['timeout_ms', 'max_tool_calls', 'max_output_bytes', 'max_memory_bytes', 'max_source_bytes'];

    public const FIX_KEYS = ['null_as_absent'];

    /**
     * @param  array<string, array<string, mixed>>  $runners  the blocks, without blank values (rule 14.4)
     */
    public function __construct(
        public bool $enabled,
        public string $default,
        public Limits $limits,
        public int $maxSourceBytes,
        /** Null: the default of the host (Description::defaultBytes(), rule 14.29). */
        public ?int $descriptionBytes,
        public bool $hints,
        public bool $nullAsAbsent,
        public array $runners,
    ) {}

    /**
     * Check the shared keys of a config array that has no blank values.
     *
     * @param  array<array-key, mixed>  $config
     *
     * @throws InvalidConfig for a bad value or an unknown key
     */
    public static function from(array $config): self
    {
        foreach (array_keys($config) as $key) {
            if (! in_array($key, self::TOP_KEYS, true)) {
                throw new InvalidConfig((string) $key, $config[$key], 'is not a key of the codemode config. Keys: '.implode(', ', self::TOP_KEYS).'.');
            }
        }

        $enabled = self::boolean($config, 'enabled');
        $hints = self::boolean($config, 'hints');

        $default = $config['default'] ?? Config::DEFAULTS['default'];

        if (! is_string($default) || ! self::isName($default)) {
            throw new InvalidConfig('default', $default, 'must be a runner name: letters, digits, _, - and ., starting with a letter or digit.');
        }

        $limits = self::section($config, 'limits', self::LIMIT_KEYS);

        try {
            $limitValues = Limits::fromArray($limits);
        } catch (InvalidArgumentException $e) {
            $key = self::keyIn($e->getMessage(), array_keys(Limits::KEYS));

            throw new InvalidConfig("limits.{$key}", $limits[$key] ?? null, 'is not valid: '.$e->getMessage(), $e);
        }

        $maxSource = self::integer($limits, 'max_source_bytes', Config::DEFAULTS['limits']['max_source_bytes'], 1, 'limits.');
        $description = ($config['description_bytes'] ?? null) === null ? null : self::integer($config, 'description_bytes', Description::DEFAULT_BYTES, Config::MIN_DESCRIPTION_BYTES);

        $fixes = self::section($config, 'fixes', self::FIX_KEYS);
        $nullAsAbsent = self::boolean($fixes, 'null_as_absent', 'fixes.', Config::DEFAULTS['fixes']['null_as_absent']);

        $runners = $config['runners'] ?? [];

        if (! is_array($runners)) {
            throw new InvalidConfig('runners', $runners, 'must be an array of runner blocks.');
        }

        foreach ($runners as $name => $block) {
            if (! is_string($name) || ! self::isName($name)) {
                throw new InvalidConfig("runners.{$name}", $block, 'has a key that is not a runner name.');
            }

            if (! is_array($block)) {
                throw new InvalidConfig("runners.{$name}", $block, 'must be an array with a driver key.');
            }
        }

        return new self($enabled, $default, $limitValues, $maxSource, $description, $hints, $nullAsAbsent, $runners);
    }

    /**
     * The block of a runner name, checked for the keys that the manager owns:
     * `driver` and `start_timeout_ms` (rule 14.6). A name with no block gives
     * ['driver' => <name>] (rule 14.11).
     *
     * @return array<string, mixed>
     *
     * @throws InvalidConfig
     */
    public function block(string $name): array
    {
        if (! array_key_exists($name, $this->runners)) {
            return ['driver' => $name];
        }

        $block = $this->runners[$name];

        if (! array_key_exists('driver', $block)) {
            throw new InvalidConfig("runners.{$name}.driver", null, 'is missing. A runner block names its driver.');
        }

        if (! is_string($block['driver']) || ! self::isName($block['driver'])) {
            throw new InvalidConfig("runners.{$name}.driver", $block['driver'], 'must be a driver name.');
        }

        if (($block['start_timeout_ms'] ?? null) !== null) {
            self::integer($block, 'start_timeout_ms', 1, 1, "runners.{$name}.");
        }

        return $block;
    }

    public static function isName(string $name): bool
    {
        return preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]*\z/', $name) === 1;
    }

    /**
     * @param  array<array-key, mixed>  $config
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private static function section(array $config, string $name, array $keys): array
    {
        $section = $config[$name] ?? [];

        if (! is_array($section)) {
            throw new InvalidConfig($name, $section, 'must be an array.');
        }

        foreach (array_keys($section) as $key) {
            if (! in_array($key, $keys, true)) {
                throw new InvalidConfig("{$name}.{$key}", $section[$key], "is not a key of {$name}. Keys: ".implode(', ', $keys).'.');
            }
        }

        return $section;
    }

    /**
     * A boolean setting: true, false, 1, 0, "1", "0", "true" or "false"
     * (BooleanSetting). Each other value is a config fault.
     *
     * @param  array<array-key, mixed>  $config
     */
    private static function boolean(array $config, string $key, string $prefix = '', ?bool $default = null): bool
    {
        $value = $config[$key] ?? $default ?? Config::DEFAULTS[$key];

        return BooleanSetting::tryFrom($value) ?? throw new InvalidConfig($prefix.$key, $value, 'must be true or false.');
    }

    /**
     * An integer, or a string of digits, of $min or more.
     *
     * @param  array<array-key, mixed>  $config
     */
    private static function integer(array $config, string $key, int $default, int $min, string $prefix = ''): int
    {
        $value = $config[$key] ?? $default;

        if (is_string($value) && $value !== '' && ctype_digit($value) && strlen(ltrim($value, '0')) <= 18) {
            $value = (int) $value;
        }

        if (! is_int($value) || $value < $min) {
            throw new InvalidConfig($prefix.$key, $config[$key] ?? null, "must be an integer of {$min} or more.");
        }

        return $value;
    }

    /**
     * The first key of $keys that a message names.
     *
     * @param  list<string>  $keys
     */
    private static function keyIn(string $message, array $keys): string
    {
        foreach ($keys as $key) {
            if (str_contains($message, $key)) {
                return $key;
            }
        }

        return $keys[0];
    }
}
