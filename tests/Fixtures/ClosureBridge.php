<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Tests\Fixtures;

use Closure;
use CodeMode\Laravel\Bridge\HostBridge;
use CodeMode\ToolDefinition;

/**
 * A host bridge over closures: name => [inputSchema, fn (array $arguments): mixed].
 */
final class ClosureBridge extends HostBridge
{
    /** @var list<array{string, array<array-key, mixed>}> */
    public array $ran = [];

    /** @var list<array{string, array<array-key, mixed>}> */
    public array $approvalChecks = [];

    /**
     * @param  array<string, array{0: array<string, mixed>, 1: Closure, 2?: string}>  $tools
     * @param  Closure(string, array<array-key, mixed>): bool|null  $approval
     * @param  array<string, string>  $other  tools outside the scope: program name => host name
     * @param  array<string, array<string, bool>>  $annotations  program name => MCP tool annotations
     */
    public function __construct(private array $tools = [], private ?Closure $approval = null, private array $other = [], private array $annotations = []) {}

    public function annotations(): array
    {
        return $this->annotations;
    }

    public function otherTools(): array
    {
        return $this->other;
    }

    protected function tools(): array
    {
        $definitions = [];

        foreach ($this->tools as $name => $tool) {
            $definitions[] = new ToolDefinition($name, $tool[2] ?? "The {$name} tool.", $tool[0]);
        }

        return $definitions;
    }

    protected function invoke(string $name, array $arguments): mixed
    {
        $this->ran[] = [$name, $arguments];

        return ($this->tools[$name][1])($arguments);
    }

    protected function needsApproval(string $name, array $arguments): bool
    {
        $this->approvalChecks[] = [$name, $arguments];

        return $this->approval !== null && ($this->approval)($name, $arguments);
    }
}
