<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Bridge;

use RuntimeException;

/**
 * The input schema of a tool has a keyword that the bridge cannot check
 * (SPEC.md rule 14.19). The bridge calls report() with it once per tool and
 * run. The call goes on: the tool validates that part itself.
 */
final class SchemaNotChecked extends RuntimeException
{
    /**
     * @param  string  $tool  the program name
     * @param  list<string>  $keywords  each keyword with its schema path, for example "properties.n.$ref (#/other.json)"
     */
    public function __construct(public readonly string $tool, public readonly array $keywords)
    {
        parent::__construct("The input schema of tools.{$tool} has keywords that the code mode bridge cannot check: ".implode(', ', $keywords).'. The tool must validate them itself.');
    }
}
