<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Events;

use CodeMode\RunResult;

/**
 * Fired after each run (SPEC.md rule 14.31).
 *
 * $runner is the runner name (config codemode.default). $source is the
 * program that ran, after the fence is removed. $result has the line of the
 * whole source, as the model sees it. $toolNames are the program names of
 * the calls that reached the bridge, in call order, refused calls included.
 * $droppedNulls lists <tool>.<key> for each key that fixes.null_as_absent
 * dropped. laravel/ai fills the two ids; laravel/mcp leaves them null.
 */
final class ProgramExecuted
{
    /**
     * @param  list<string>  $toolNames
     * @param  list<string>  $droppedNulls
     */
    public function __construct(
        public readonly string $runner,
        public readonly string $source,
        public readonly RunResult $result,
        public readonly array $toolNames,
        public readonly array $droppedNulls = [],
        public readonly ?string $invocationId = null,
        public readonly ?string $toolInvocationId = null,
    ) {}
}
