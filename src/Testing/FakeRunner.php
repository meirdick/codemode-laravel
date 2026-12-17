<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Testing;

use Closure;
use CodeMode\Contracts\CodeRunner;
use CodeMode\Contracts\ToolBridge;
use CodeMode\ErrorType;
use CodeMode\Exceptions\ToolCallFailed;
use CodeMode\Json;
use CodeMode\RunError;
use CodeMode\Limits;
use CodeMode\RunInputs;
use CodeMode\RunResult;
use PHPUnit\Framework\Assert;

/**
 * The runner of Runner::fake() (SPEC.md rule 14.14). It records each
 * program and gives a fixed result.
 *
 * The result is a value (the program's return value), a RunResult, or
 * fn (string $source, ToolBridge $bridge) that returns either. The closure
 * may call $bridge->call() to run host tools, and may throw, for example
 * RunnerUnavailable, to test a runner fault.
 */
class FakeRunner implements CodeRunner
{
    /**
     * @var list<array{source: string, bridge: ToolBridge, limits: ?Limits, inputs: ?RunInputs}>
     */
    protected array $runs = [];

    public function __construct(protected mixed $result = null) {}

    public function run(string $source, ToolBridge $bridge, ?Limits $limits = null, ?RunInputs $inputs = null, mixed $input = null): RunResult
    {
        $this->runs[] = ['source' => $source, 'bridge' => $bridge, 'limits' => $limits, 'inputs' => $inputs];

        $counting = new CountingBridge($bridge);

        try {
            $result = $this->result instanceof Closure ? ($this->result)($source, $counting) : $this->result;
        } catch (ToolCallFailed $e) {
            // As a real runner: a tool error that the program does not catch fails the run (rule 6.6).
            return RunResult::failure(new RunError(ErrorType::Tool, $e->getMessage()), ($inputs ?? new RunInputs)->resolve(), toolCalls: $counting->count);
        }

        if ($result instanceof RunResult) {
            return $result;
        }

        return RunResult::success(Json::encode($result), ($inputs ?? new RunInputs)->resolve(), toolCalls: $counting->count);
    }

    /**
     * Assert that a program ran: the exact source (after the fence is
     * removed), or fn (string $source, ToolBridge $bridge): bool.
     */
    public function assertRan(string|Closure $expected): void
    {
        $matches = array_filter($this->runs, fn (array $run): bool => is_string($expected)
            ? $run['source'] === $expected
            : $expected($run['source'], $run['bridge']) === true);

        Assert::assertNotEmpty($matches, is_string($expected)
            ? "No program ran with this source:\n{$expected}\nPrograms that ran:\n".implode("\n---\n", $this->sources())
            : 'No program that ran matches the callback.');
    }

    public function assertRanTimes(int $times): void
    {
        Assert::assertCount($times, $this->runs, "Programs ran {$this->count()} times, expected {$times}.");
    }

    public function assertNothingRan(): void
    {
        Assert::assertSame([], $this->runs, 'Programs ran: '.$this->count().'.');
    }

    /**
     * The sources of the programs that ran, in order.
     *
     * @return list<string>
     */
    public function sources(): array
    {
        return array_column($this->runs, 'source');
    }

    /**
     * @return list<array{source: string, bridge: ToolBridge, limits: ?Limits, inputs: ?RunInputs}>
     */
    public function runs(): array
    {
        return $this->runs;
    }

    public function count(): int
    {
        return count($this->runs);
    }
}
