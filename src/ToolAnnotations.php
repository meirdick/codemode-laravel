<?php

declare(strict_types=1);

namespace CodeMode\Laravel;

/**
 * The MCP tool annotations of execute_code, from the annotations of the
 * tools in scope (SPEC.md rule 14.36a). A program can call every tool in
 * scope, so execute_code claims a safe property only when every tool has
 * it. An absent hint has its MCP default: readOnlyHint false,
 * destructiveHint true, idempotentHint false, openWorldHint true.
 */
final class ToolAnnotations
{
    private function __construct() {}

    /**
     * - readOnlyHint true when every tool in scope has readOnlyHint true.
     * - destructiveHint false when execute_code is not read-only and every
     *   tool in scope that is not read-only has destructiveHint false.
     * - idempotentHint never: a program may call a tool many times, with
     *   arguments that come from data.
     * - openWorldHint false when every tool in scope has openWorldHint
     *   false, else true.
     *
     * An empty scope is read-only and closed-world: a program can call no
     * tool.
     *
     * @param  list<array<string, mixed>>  $tools  the annotations of each tool in scope
     * @return array<string, bool>
     */
    public static function forProgram(array $tools): array
    {
        $readOnly = true;
        $destructive = false;
        $openWorld = false;

        foreach ($tools as $annotations) {
            $toolReadOnly = ($annotations['readOnlyHint'] ?? false) === true;
            $readOnly = $readOnly && $toolReadOnly;
            $destructive = $destructive || (! $toolReadOnly && ($annotations['destructiveHint'] ?? true) !== false);
            $openWorld = $openWorld || ($annotations['openWorldHint'] ?? true) !== false;
        }

        if ($readOnly) {
            return ['readOnlyHint' => true, 'openWorldHint' => $openWorld];
        }

        return [...$destructive ? [] : ['destructiveHint' => false], 'openWorldHint' => $openWorld];
    }
}
