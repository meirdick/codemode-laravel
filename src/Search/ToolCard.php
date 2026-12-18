<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Search;

/**
 * One tool a ranker can score. Not wired to search_tools. The live catalog
 * search stays the word score in laravel/mcp until an eval says otherwise.
 *
 * @internal An experiment for the search eval. Not public API: it can change in any release.
 */
final class ToolCard
{
    /**
     * @param  list<string>  $arguments  input field names
     * @param  array<string, mixed>|null  $inputSchema  the inputSchema of the tool definition, or null
     */
    public function __construct(
        public readonly string $name,
        public readonly string $description,
        public readonly array $arguments = [],
        public readonly ?array $inputSchema = null,
    ) {}

    /**
     * The schema text that search_tools in laravel/mcp scores: the inputSchema as JSON. With no
     * inputSchema, a schema with the argument names and empty property schemas. That text has no
     * property types or descriptions, so a word in them scores only with an inputSchema.
     */
    public function schemaText(): string
    {
        $schema = $this->inputSchema ?? [
            'type' => 'object',
            'properties' => $this->arguments === []
                ? (object) []
                : array_fill_keys($this->arguments, (object) []),
        ];

        return json_encode($schema, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
    }

    /** The text a ranker reads: the name, the description, and the argument names. */
    public function document(): string
    {
        $args = $this->arguments === [] ? '' : ' '.implode(' ', $this->arguments);

        return $this->name.' '.$this->description.$args;
    }
}
