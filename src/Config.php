<?php

declare(strict_types=1);

namespace CodeMode\Laravel;

/**
 * The published file config/codemode.php as data (SPEC.md rules 14.2 to 14.4).
 *
 * DEFAULTS is the published file with each env() call replaced by its
 * default. A test compares the two, so they cannot change apart.
 */
final class Config
{
    /** The config key. */
    public const KEY = 'codemode';

    /** The publish tag. */
    public const TAG = 'codemode-config';

    public const DEFAULTS = [
        'enabled' => true,
        'default' => 'interpreter',
        'limits' => [
            'timeout_ms' => 10000,
            'max_tool_calls' => 50,
            'max_output_bytes' => 65536,
            'max_memory_bytes' => 67108864,
            'max_source_bytes' => 65536,
        ],
        'description_bytes' => null,
        'hints' => true,
        'fixes' => [
            'null_as_absent' => false,
        ],
        'runners' => [
            'interpreter' => [
                'driver' => 'interpreter',
                'max_steps' => 1000000,
            ],
            'process' => [
                'driver' => 'process',
                'binary' => null,
                'start_timeout_ms' => 2000,
            ],
            'workerd' => [
                'driver' => 'workerd',
                'url' => 'http://127.0.0.1:8787',
                'token' => null,
                'bridge' => 'websocket',
                'keep_connection' => true,
                'start_timeout_ms' => 2000,
                'bwrap' => null,
            ],
            'cloudflare' => [
                'driver' => 'cloudflare',
                'url' => null,
                'token' => null,
                'bridge' => 'websocket',
                'keep_connection' => false,
                'start_timeout_ms' => 5000,
                'worker' => null,
            ],
            'sandbox' => [
                'driver' => 'sandbox',
                'provider' => 'docker',
                'image' => 'codemode-sandbox:0.1',
                'start_timeout_ms' => 5000,
            ],
        ],
    ];

    /**
     * The env variable that the published file reads for a key (rule 14.6:
     * the log names it).
     */
    public const ENV = [
        'enabled' => 'CODEMODE_ENABLED',
        'default' => 'CODEMODE_RUNNER',
        'limits.timeout_ms' => 'CODEMODE_TIMEOUT_MS',
        'limits.max_tool_calls' => 'CODEMODE_MAX_TOOL_CALLS',
        'limits.max_output_bytes' => 'CODEMODE_MAX_OUTPUT_BYTES',
        'limits.max_memory_bytes' => 'CODEMODE_MAX_MEMORY_BYTES',
        'limits.max_source_bytes' => 'CODEMODE_MAX_SOURCE_BYTES',
        'description_bytes' => 'CODEMODE_DESCRIPTION_BYTES',
        'runners.process.binary' => 'CODEMODE_PROCESS_BINARY',
        'runners.workerd.url' => 'CODEMODE_WORKERD_URL',
        'runners.workerd.token' => 'CODEMODE_WORKERD_TOKEN',
        'runners.workerd.bwrap' => 'CODEMODE_WORKERD_BWRAP',
        'runners.cloudflare.url' => 'CODEMODE_CLOUDFLARE_URL',
        'runners.cloudflare.token' => 'CODEMODE_CLOUDFLARE_TOKEN',
        'runners.cloudflare.worker' => 'CODEMODE_CLOUDFLARE_WORKER',
        'runners.sandbox.provider' => 'CODEMODE_SANDBOX_PROVIDER',
        'runners.sandbox.image' => 'CODEMODE_SANDBOX_IMAGE',
    ];

    /** The minimum of description_bytes (rule 14.29). */
    public const MIN_DESCRIPTION_BYTES = 4096;

    private function __construct() {}

    /**
     * The path of the published file in this package.
     */
    public static function path(): string
    {
        return dirname(__DIR__).'/config/codemode.php';
    }

    /**
     * Rule 14.4: a blank env value counts as unset. Each '' at any depth
     * becomes the value at the same key of DEFAULTS. When DEFAULTS has no
     * such key, the key is removed, so the factory's own default applies.
     *
     * @param  array<array-key, mixed>  $config
     * @param  array<array-key, mixed>|null  $defaults  the part of DEFAULTS at the same depth
     * @return array<array-key, mixed>
     */
    public static function withoutBlanks(array $config, ?array $defaults = self::DEFAULTS): array
    {
        foreach ($config as $key => $value) {
            $default = is_array($defaults) && array_key_exists($key, $defaults) ? $defaults[$key] : null;
            $known = is_array($defaults) && array_key_exists($key, $defaults);

            if ($value === '') {
                if ($known) {
                    $config[$key] = $default;
                } else {
                    unset($config[$key]);
                }

                continue;
            }

            if (is_array($value)) {
                $config[$key] = self::withoutBlanks($value, is_array($default) ? $default : null);
            }
        }

        return $config;
    }

    /**
     * The env variable for a dotted key, or null when the published file
     * does not read the key from one.
     */
    public static function envFor(string $key): ?string
    {
        return self::ENV[$key] ?? null;
    }
}
