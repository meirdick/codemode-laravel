<?php

// config/codemode.php, published by: php artisan vendor:publish --tag=codemode-config
// codemode/laravel-mcp and codemode/laravel-ai both read this file.
// A blank env value (KEY=) counts as unset: the package puts its default back.

return [

    // Turn execute_code off everywhere without a deploy: false or 0.
    // Each boolean setting takes true, false, 1, 0, "true" and "false".
    'enabled' => env('CODEMODE_ENABLED', true),

    // The runner for execute_code: a block name under 'runners', or a driver
    // name that an installed runner package declares.
    'default' => env('CODEMODE_RUNNER', 'interpreter'),

    'limits' => [
        // Program time, tool time included; runner start not included.
        // Checked between tool calls: a slow tool is not stopped.
        'timeout_ms' => env('CODEMODE_TIMEOUT_MS', 10000),
        'max_tool_calls' => env('CODEMODE_MAX_TOOL_CALLS', 50),
        'max_output_bytes' => env('CODEMODE_MAX_OUTPUT_BYTES', 65536),    // result JSON plus log lines
        'max_memory_bytes' => env('CODEMODE_MAX_MEMORY_BYTES', 67108864), // the program, not the PHP of a tool
        'max_source_bytes' => env('CODEMODE_MAX_SOURCE_BYTES', 65536),
    ],

    // Size of the execute_code description in bytes (4096 or more).
    // When it is not set: 6144 in laravel/mcp and 16384 in laravel/ai. In
    // laravel/mcp, search_tools gives the input schemas of the tools that
    // do not fit. Set 16384 to get the larger description in laravel/mcp.
    'description_bytes' => env('CODEMODE_DESCRIPTION_BYTES'),

    // Extra error texts for the model. They never change a value.
    'hints' => true,

    // Host fixes that can change a value. Off by default.
    'fixes' => [
        'null_as_absent' => false,
    ],

    // Each block: 'driver', 'start_timeout_ms' and the runner's own keys.
    // An unknown key is an error (misconfigured).
    'runners' => [

        // Pure PHP. No install step.
        'interpreter' => [
            'driver' => 'interpreter',
            'max_steps' => 1000000,
        ],

        // composer require codemode/runner-process; vendor/bin/codemode-engine-install
        'process' => [
            'driver' => 'process',
            'binary' => env('CODEMODE_PROCESS_BINARY'), // blank: the installed engine
            'start_timeout_ms' => 2000,
        ],

        // composer require codemode/runner-workerd; vendor/bin/codemode-workerd
        'workerd' => [
            'driver' => 'workerd',
            'url' => env('CODEMODE_WORKERD_URL', 'http://127.0.0.1:8787'),
            'token' => env('CODEMODE_WORKERD_TOKEN'),
            'bridge' => 'websocket',   // websocket | replay
            'keep_connection' => true, // keep the socket to the sidecar between runs
            'start_timeout_ms' => 2000,
            // Run the sidecar in bwrap (Linux namespaces, no network; needs a
            // unix:// URL): true | false (1 and 0 also). codemode:install
            // workerd writes it. Another value (yes, on) makes the workerd
            // runner misconfigured. Not set: codemode:start tries bwrap, and
            // with no terminal it fails when bwrap cannot run.
            'bwrap' => env('CODEMODE_WORKERD_BWRAP'),
        ],

        // composer require codemode/runner-cloudflare; php artisan codemode:install cloudflare
        // (it offers the deploy at a terminal, and checks the Worker)
        'cloudflare' => [
            'driver' => 'cloudflare',
            'url' => env('CODEMODE_CLOUDFLARE_URL'),
            'token' => env('CODEMODE_CLOUDFLARE_TOKEN'),
            'bridge' => 'websocket',    // websocket | replay
            'keep_connection' => false, // true is faster (90 vs 170 ms); idle billing not measured
            'start_timeout_ms' => 5000,
            'worker' => env('CODEMODE_CLOUDFLARE_WORKER'), // the Worker name, for the deploy command of a fault text
        ],

        // composer require codemode/runner-sandbox; php artisan codemode:install sandbox
        // (it installs the engine of codemode/runner-process, builds the image
        // with docker or podman, and checks one run)
        'sandbox' => [
            'driver' => 'sandbox',
            'provider' => env('CODEMODE_SANDBOX_PROVIDER', 'docker'), // docker | podman
            'image' => env('CODEMODE_SANDBOX_IMAGE', 'codemode-sandbox:0.2'),
            'start_timeout_ms' => 5000,
        ],

    ],

];
