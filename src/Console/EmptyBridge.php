<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Console;

use CodeMode\Contracts\ToolBridge;
use CodeMode\Exceptions\ToolCallFailed;

/**
 * A bridge with no tools, for the check program of codemode:runners.
 *
 * @internal
 */
final class EmptyBridge implements ToolBridge
{
    public function definitions(): array
    {
        return [];
    }

    public function call(string $name, array $arguments): mixed
    {
        throw new ToolCallFailed("tools.{$name} is not a tool of this run.");
    }
}
