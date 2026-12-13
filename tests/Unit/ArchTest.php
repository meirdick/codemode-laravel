<?php

declare(strict_types=1);

arch('the package has no dependency on laravel/mcp or laravel/ai')
    ->expect('CodeMode\Laravel')
    ->not->toUse(['Laravel\Mcp', 'Laravel\Ai']);

arch('the package keeps no copy of a core helper')
    ->expect('CodeMode\Laravel')
    ->not->toHaveSuffix('SourceNormalizer')
    ->not->toHaveSuffix('ToolNames')
    ->not->toHaveSuffix('Signatures')
    ->not->toHaveSuffix('ToolResult');

arch('the package uses no PHP 8.3 function')
    ->expect('CodeMode\Laravel')
    ->not->toUse(['json_validate', 'mb_str_pad', 'str_increment', 'str_decrement']);

arch('the package uses strict types')
    ->expect('CodeMode\Laravel')
    ->toUseStrictTypes();

arch('the package has no hard dependency on a runner package')
    ->expect('CodeMode\Laravel')
    ->not->toUse(['CodeMode\Workerd', 'CodeMode\Process', 'CodeMode\Sandbox', 'CodeMode\Cloudflare']);
