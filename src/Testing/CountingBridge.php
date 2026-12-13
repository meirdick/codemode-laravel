<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Testing;

use CodeMode\Contracts\ToolBridge;

/**
 * Counts the calls that a fake program passes to the bridge (rule 4.7).
 */
final class CountingBridge implements ToolBridge
{
    public int $count = 0;

    public function __construct(public readonly ToolBridge $bridge) {}

    public function definitions(): array
    {
        return $this->bridge->definitions();
    }

    public function call(string $name, array $arguments): mixed
    {
        $this->count++;

        return $this->bridge->call($name, $arguments);
    }
}
