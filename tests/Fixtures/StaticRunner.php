<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Tests\Fixtures;

use CodeMode\Contracts\Closeable;
use CodeMode\Contracts\CodeRunner;
use CodeMode\Contracts\ToolBridge;
use CodeMode\Limits;
use CodeMode\RunInputs;
use CodeMode\RunResult;

/**
 * A runner that gives one fixed json text and counts close() calls.
 */
final class StaticRunner implements CodeRunner, Closeable
{
    public int $closed = 0;

    public int $runs = 0;

    public function __construct(private string $json = '1') {}

    public function run(string $source, ToolBridge $bridge, ?Limits $limits = null, ?RunInputs $inputs = null, mixed $input = null): RunResult
    {
        $this->runs++;

        return RunResult::success($this->json, ($inputs ?? new RunInputs)->resolve());
    }

    public function close(): void
    {
        $this->closed++;
    }
}
