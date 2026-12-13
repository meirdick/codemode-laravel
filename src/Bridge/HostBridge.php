<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Bridge;

use CodeMode\Contracts\ToolBridge;
use CodeMode\Exceptions\RunAborted;
use CodeMode\Exceptions\ToolCallFailed;
use CodeMode\Json;
use CodeMode\ToolDefinition;
use LogicException;
use stdClass;
use Throwable;

/**
 * The bridge base of a host package (SPEC.md rules 14.18 to 14.24).
 *
 * A host package gives tools() and invoke(). HostTools maps host tool
 * names to program names. This class does the rest. definitions() reads
 * tools() once and keeps the list for the run. For each call, in this order:
 *
 * 1. The name: a name that is not in definitions() is ToolCallFailed and
 *    the tool does not run (rule 14.18, the security boundary).
 * 2. fixes.null_as_absent, when on: a null for an optional field whose
 *    schema does not allow null is dropped and recorded (rule 14.24).
 * 3. The arguments against the input schema with JSON types (rule 14.19).
 *    SchemaCheck lists the keywords that it checks. For a schema with a
 *    keyword that constrains a value and that it cannot check, the bridge
 *    calls report() with SchemaNotChecked once per tool, and the tool
 *    validates that part itself.
 * 4. needsApproval() with the real arguments (rule 14.19).
 * 5. Each stdClass becomes an array (rule 14.22).
 * 6. invoke(). ToolCallFailed and RunAborted pass through. Any other
 *    Throwable is a host fault (rule 4.8): the bridge records the tool name
 *    and throws it again, so the runner stops the run.
 * 7. The value must be JSON data (rule 5.3); else the bridge records a host
 *    fault and throws InvalidArgumentException.
 *
 * Every call that reaches the bridge is recorded (call()), refused ones too.
 *
 * One bridge object serves one run: Host::execute() refuses a bridge that
 * has served a run. A Throwable from tools() is a host fault too.
 */
abstract class HostBridge implements ToolBridge
{
    /** @var list<ToolCall> */
    private array $calls = [];

    /** @var list<string> */
    private array $droppedNulls = [];

    private ?string $faultTool = null;

    private ?Throwable $fault = null;

    private ?RunAborted $aborted = null;

    private bool $nullAsAbsent = false;

    /** @var list<ToolDefinition>|null */
    private ?array $definitions = null;

    /** @var array<string, ToolDefinition> */
    private array $byName = [];

    private bool $served = false;

    /** @var array<string, true> tools whose schema has a keyword that the bridge cannot check */
    private array $reported = [];

    /**
     * The tools that a program can call in this run, with program names
     * (rule 4.9; HostTools maps host names). The bridge reads this once.
     *
     * @return list<ToolDefinition>
     */
    abstract protected function tools(): array;

    /**
     * Run one host tool. The arguments are checked and have no stdClass.
     * Return null, bool, int, float, string, an array or stdClass.
     *
     * Throw ToolCallFailed for a failure of the tool, as the package's direct
     * call shows it (rule 14.23). Any other Throwable is a host fault.
     *
     * @param  string  $name  the program name
     * @param  array<array-key, mixed>  $arguments
     *
     * @throws ToolCallFailed
     * @throws RunAborted
     */
    abstract protected function invoke(string $name, array $arguments): mixed;

    /**
     * True when the call needs approval (rule 14.19). Such a call fails: a
     * program cannot pause. A Throwable from here is a host fault.
     *
     * @param  array<array-key, mixed>  $arguments  the real arguments, after step 5
     */
    protected function needsApproval(string $name, array $arguments): bool
    {
        return false;
    }

    /**
     * The tools of the server that execute_tools can run but a program
     * cannot (they are outside the scope): program name => host name. The
     * unknown-tool hint names execute_tools for them (rule 14.27). Only
     * tools that the current request may see. Default: none.
     *
     * @return array<string, string>
     */
    public function otherTools(): array
    {
        return [];
    }

    /**
     * The MCP tool annotations of the tools of this run, by program name
     * (readOnlyHint, destructiveHint, idempotentHint, openWorldHint). A
     * tool with no entry has none. The calls-that-ran hint uses them (rule
     * 14.27). Default: none.
     *
     * @return array<string, array<string, mixed>>
     */
    public function annotations(): array
    {
        return [];
    }

    /**
     * True when a tool of this run can change data: its readOnlyHint is not
     * true. A Throwable from annotations() or the tool list counts as true.
     */
    final public function changesData(): bool
    {
        try {
            $annotations = $this->annotations();

            foreach ($this->definitions() as $definition) {
                if (($annotations[$definition->name]['readOnlyHint'] ?? false) !== true) {
                    return true;
                }
            }
        } catch (Throwable) {
            return true;
        }

        return false;
    }

    /**
     * The tools of this run: tools(), read once and kept. A Throwable from
     * tools() is a host fault: the bridge records it and throws it again, on
     * this call and on each later call, without a second read of tools().
     *
     * @return list<ToolDefinition>
     */
    final public function definitions(): array
    {
        if ($this->definitions !== null) {
            return $this->definitions;
        }

        // The tool list threw before: throw the same fault, do not read tools() again.
        if ($this->fault !== null) {
            throw $this->fault;
        }

        try {
            $definitions = $this->tools();
        } catch (Throwable $e) {
            $this->fault ??= $e;

            throw $e;
        }

        $byName = [];

        foreach ($definitions as $definition) {
            if (! $definition instanceof ToolDefinition) {
                $e = new LogicException(static::class.'::tools() must return a list of '.ToolDefinition::class.', got '.get_debug_type($definition).'.');
                $this->fault ??= $e;

                throw $e;
            }

            $byName[$definition->name] = $definition;
        }

        $this->byName = $byName;

        return $this->definitions = array_values($definitions);
    }

    /**
     * Mark the bridge as used by a run. Host::execute() calls it first.
     *
     * @internal
     *
     * @throws LogicException when the bridge has served a run
     */
    final public function begin(): void
    {
        if ($this->served) {
            throw new LogicException('This '.static::class.' object has served a run. Make a new bridge object for each run of Host::execute().');
        }

        $this->served = true;
    }

    final public function call(string $name, array $arguments): mixed
    {
        $this->calls[] = $call = new ToolCall($name, ToolCall::REFUSED);

        try {
            $definition = $this->definition($name);
        } catch (Throwable $e) {
            throw $this->stop($call, $e);
        }

        if ($definition === null) {
            throw new ToolCallFailed("tools.{$name} is not a tool of this run. Call only the tools of the execute_code description.");
        }

        if ($this->nullAsAbsent) {
            $arguments = $this->dropNulls($definition, $arguments);
        }

        $call->unknownKeys = SchemaCheck::unknownKeys($definition->inputSchema, $arguments);

        if ($call->unknownKeys !== []) {
            $properties = $definition->inputSchema['properties'];
            $call->knownKeys = array_map('strval', array_keys($properties instanceof stdClass ? get_object_vars($properties) : $properties));
        }

        $check = new SchemaCheck;
        $errors = $check->errors($definition->inputSchema, $arguments);

        if ($check->unchecked() !== [] && ! isset($this->reported[$name])) {
            $this->reported[$name] = true;
            report(new SchemaNotChecked($name, $check->unchecked()));
        }

        if ($errors !== []) {
            $call->nullForOptional = $check->nullForOptional();

            throw new ToolCallFailed("tools.{$name} did not run: its arguments do not match its schema. ".implode(' ', $errors));
        }

        $arguments = self::toArrays($arguments);

        try {
            $approval = $this->needsApproval($name, $arguments);
        } catch (ToolCallFailed $e) {
            throw $e;
        } catch (Throwable $e) {
            throw $this->stop($call, $e);
        }

        if ($approval) {
            throw new ToolCallFailed("tools.{$name} needs approval. Call it directly, not from a program.");
        }

        try {
            $value = $this->invoke($name, $arguments);
        } catch (ToolCallFailed $e) {
            $call->status = ToolCall::FAILED;

            throw $e;
        } catch (Throwable $e) {
            throw $this->stop($call, $e);
        }

        try {
            Json::encode($value);
        } catch (Throwable $e) {
            throw $this->stop($call, $e);
        }

        $call->status = ToolCall::RAN;
        $call->value = $value;

        return $value;
    }

    /**
     * Turn fixes.null_as_absent on or off. The host run path sets it from
     * the config before each run.
     */
    final public function useNullAsAbsent(bool $on): static
    {
        $this->nullAsAbsent = $on;

        return $this;
    }

    /**
     * Every call that reached the bridge, in call order.
     *
     * @return list<ToolCall>
     */
    final public function calls(): array
    {
        return $this->calls;
    }

    /**
     * The program names of the calls, in call order.
     *
     * @return list<string>
     */
    final public function toolNames(): array
    {
        return array_map(fn (ToolCall $call): string => $call->name, $this->calls);
    }

    /**
     * <tool>.<key> for each key that null_as_absent dropped.
     *
     * @return list<string>
     */
    final public function droppedNulls(): array
    {
        return $this->droppedNulls;
    }

    /**
     * The Throwable of a host fault, when one stopped the run.
     */
    final public function fault(): ?Throwable
    {
        return $this->fault;
    }

    /**
     * The program name of the call during which the host fault occurred.
     * Null when tools() threw before any call.
     */
    final public function faultTool(): ?string
    {
        return $this->faultTool;
    }

    /**
     * The RunAborted that a host tool or host code threw, when one did.
     */
    final public function aborted(): ?RunAborted
    {
        return $this->aborted;
    }

    /**
     * Each stdClass becomes an array, at any depth (rule 14.22).
     */
    final public static function toArrays(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }

        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if (is_array($item) || $item instanceof stdClass) {
                    $value[$key] = self::toArrays($item);
                }
            }
        }

        return $value;
    }

    private function definition(string $name): ?ToolDefinition
    {
        $this->definitions();

        return $this->byName[$name] ?? null;
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     * @return array<array-key, mixed>
     */
    private function dropNulls(ToolDefinition $definition, array $arguments): array
    {
        $schema = $definition->inputSchema;
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];

        foreach ($arguments as $key => $value) {
            $key = (string) $key;

            if ($value === null && array_key_exists($key, $properties) && ! in_array($key, $required, true) && ! SchemaCheck::allowsNull($properties[$key], $schema)) {
                unset($arguments[$key]);
                $this->droppedNulls[] = "{$definition->name}.{$key}";
            }
        }

        return $arguments;
    }

    private function stop(ToolCall $call, Throwable $e): Throwable
    {
        $call->status = ToolCall::STOPPED;

        if ($e instanceof RunAborted) {
            $this->aborted ??= $e;

            return $e;
        }

        // A Throwable of tools() during this call names this call's tool.
        if ($this->fault === null || ($this->fault === $e && $this->faultTool === null)) {
            $this->fault = $e;
            $this->faultTool = $call->name;
        }

        return $e;
    }
}
