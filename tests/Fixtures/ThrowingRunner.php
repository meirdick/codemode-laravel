<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Tests\Fixtures;

use CodeMode\Contracts\CodeRunner;
use CodeMode\Contracts\ToolBridge;
use CodeMode\Limits;
use CodeMode\RunInputs;
use CodeMode\RunResult;
use Throwable;

/**
 * A runner whose run() throws a fixed Throwable, after it makes the given tool calls.
 */
final class ThrowingRunner implements CodeRunner
{
    /**
     * @param  list<string>  $calls  tool names to call first; a Throwable of a call is thrown again
     */
    public function __construct(private Throwable $throw, private array $calls = []) {}

    public function run(string $source, ToolBridge $bridge, ?Limits $limits = null, ?RunInputs $inputs = null, mixed $input = null): RunResult
    {
        foreach ($this->calls as $name) {
            $bridge->call($name, []);
        }

        throw $this->throw;
    }
}
