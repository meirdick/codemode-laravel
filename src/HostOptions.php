<?php

declare(strict_types=1);

namespace CodeMode\Laravel;

/**
 * The rules that differ by host package (SPEC.md rules 14.26, 14.28,
 * 14.29). Use HostOptions::mcp() or HostOptions::ai().
 */
final readonly class HostOptions
{
    /**
     * @param  bool  $executeToolsListed  execute_tools is listed beside execute_code: a runner fault text ends with " Use execute_tools." (rule 14.26)
     * @param  bool  $searchTools  search_tools is listed: the description holds the program-name rule and the scope sentence, and the name list ends with "and N more: use search_tools" (rules 14.28, 14.29). When false, a tool that does not fit is listed by name and the first line of its description.
     * @param  list<string>  $directTools  the names of the tools in the scope that are also direct tools; the description names them (rule 14.28)
     */
    public function __construct(
        public bool $executeToolsListed = false,
        public bool $searchTools = false,
        public array $directTools = [],
    ) {}

    /**
     * laravel/mcp: search_tools and execute_tools stay listed beside execute_code (rule 14.30).
     *
     * @param  list<string>  $directTools  the MCP names of the scope tools that the server also lists directly
     */
    public static function mcp(array $directTools = []): self
    {
        return new self(executeToolsListed: true, searchTools: true, directTools: $directTools);
    }

    /**
     * laravel/ai: no search_tools and no execute_tools.
     *
     * @param  list<string>  $directTools  the names of the scope tools that the agent also lists directly
     */
    public static function ai(array $directTools = []): self
    {
        return new self(executeToolsListed: false, searchTools: false, directTools: $directTools);
    }
}
