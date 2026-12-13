<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Events;

use CodeMode\RunnerFault;

/**
 * Fired on a runner fault (SPEC.md rule 14.31). $runner is the runner name
 * (config codemode.default). The host also calls report() with the
 * RunnerUnavailable, so the log has the cause.
 */
final class RunnerFailed
{
    public function __construct(
        public readonly string $runner,
        public readonly RunnerFault $reason,
    ) {}
}
