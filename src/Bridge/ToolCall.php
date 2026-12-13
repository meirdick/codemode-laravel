<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Bridge;

/**
 * The record of one call that reached the bridge. The hints use it
 * (SPEC.md rule 14.27).
 */
final class ToolCall
{
    /** The tool ran and returned a value. */
    public const RAN = 'ran';

    /** The bridge refused the call before the tool ran: name, schema or approval (rules 14.18, 14.19). */
    public const REFUSED = 'refused';

    /** The tool ran and failed with ToolCallFailed. */
    public const FAILED = 'failed';

    /** The bridge or host code threw another Throwable (rule 4.8), or RunAborted. */
    public const STOPPED = 'stopped';

    /**
     * @param  string  $name  the program name
     * @param  bool  $nullForOptional  the schema check refused null for an optional field
     * @param  list<string>  $unknownKeys  top-level argument keys that the schema does not list (SchemaCheck::unknownKeys())
     * @param  list<string>  $knownKeys  the keys of the schema's properties, when $unknownKeys is not empty
     */
    public function __construct(
        public readonly string $name,
        public string $status = self::RAN,
        public mixed $value = null,
        public bool $nullForOptional = false,
        public array $unknownKeys = [],
        public array $knownKeys = [],
    ) {}
}
