<?php

declare(strict_types=1);

namespace CodeMode\Laravel;

use CodeMode\RunnerFault;
use CodeMode\RunResult;
use Throwable;

/**
 * What a host package sends to the model for one execute_code call: the
 * envelope text of rule 14.25 and an error flag (laravel/mcp: isError).
 */
final readonly class Answer
{
    public const OK = 'ok';

    public const PROGRAM_ERROR = 'error';

    public const UNAVAILABLE = 'unavailable';

    public const HOST = 'host';

    public const ABORTED = 'aborted';

    /** Code mode is off (rule 14.8). */
    public const OFF = 'off';

    /**
     * @param  string  $kind  one of the constants of this class
     * @param  RunResult|null  $result  the run result, with the line of the whole source (rows ok and error)
     * @param  RunnerFault|null  $fault  the reason of a runner fault
     * @param  Throwable|null  $exception  the RunnerUnavailable, the host fault or the RunAborted
     */
    public function __construct(
        public string $text,
        public bool $isError,
        public string $kind,
        public ?RunResult $result = null,
        public ?RunnerFault $fault = null,
        public ?Throwable $exception = null,
    ) {}
}
