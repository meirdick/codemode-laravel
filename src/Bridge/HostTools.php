<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Bridge;

use CodeMode\ToolDefinition;
use CodeMode\Tools\ToolNames;
use InvalidArgumentException;

/**
 * The tools of one run with their program names (SPEC.md rule 14.20), for a
 * HostBridge: tools() returns definitions(), and invoke() finds the host
 * tool with tool().
 *
 * Give the constructor every host name of the catalog, in catalog order,
 * also the names of tools that the current user may not see, so that a
 * program name does not change with the user. Then add() each tool that a
 * program may call in this run.
 *
 *     $tools = new HostTools($catalog->map->name());
 *
 *     foreach ($visible as $tool) {
 *         $tools->add($tool->name(), $tool, $tool->description(), $tool->inputSchema());
 *     }
 *
 * @template TTool
 */
final class HostTools
{
    private ToolNames $names;

    /** @var array<string, ToolDefinition> program name => definition */
    private array $definitions = [];

    /** @var array<string, TTool> program name => host tool */
    private array $tools = [];

    /**
     * @param  iterable<string>  $catalog  every host name of the catalog, in catalog order
     */
    public function __construct(iterable $catalog)
    {
        $this->names = new ToolNames($catalog);
    }

    /**
     * Add one tool that a program may call. Returns its program name.
     *
     * @param  TTool  $tool  the host tool object, for invoke()
     * @param  array<string, mixed>  $inputSchema
     * @param  array<string, mixed>|null  $outputSchema
     *
     * @throws InvalidArgumentException when the catalog of the constructor does not have the host name, or the tool was added before
     */
    public function add(string $hostName, mixed $tool, string $description = '', array $inputSchema = ['type' => 'object'], ?array $outputSchema = null): string
    {
        $name = $this->names->programName($hostName);

        if ($name === null) {
            throw new InvalidArgumentException("The tool [{$hostName}] is not in the catalog that HostTools was made with. Give the constructor every host name of the catalog.");
        }

        if (isset($this->definitions[$name])) {
            throw new InvalidArgumentException("The tool [{$hostName}] was added before.");
        }

        $this->definitions[$name] = new ToolDefinition($name, $description, $inputSchema, $outputSchema);
        $this->tools[$name] = $tool;

        return $name;
    }

    /**
     * The definitions with program names, in the order of add().
     *
     * @return list<ToolDefinition>
     */
    public function definitions(): array
    {
        return array_values($this->definitions);
    }

    /**
     * The host tool of a program name, or null when no added tool has it.
     *
     * @return TTool|null
     */
    public function tool(string $programName): mixed
    {
        return $this->tools[$programName] ?? null;
    }

    /**
     * The program name of a host name of the catalog, also of a tool that
     * was not added, or null when the catalog does not have the name.
     */
    public function programName(string $hostName): ?string
    {
        return $this->names->programName($hostName);
    }

    /**
     * The host name of an added tool, or null.
     */
    public function hostName(string $programName): ?string
    {
        return isset($this->definitions[$programName]) ? $this->names->hostName($programName) : null;
    }
}
