<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Search;

/**
 * The search_tools score from laravel/mcp, copied so this package can compare
 * rankers without changing that search. An exact term list on the name is 8.
 * Each query term adds 4 in the name, 2 in the description, and 1 in the
 * schema text (ToolCard::schemaText(), the JSON that laravel/mcp reads). A
 * term that matches nothing scores 0 and drops out.
 *
 * @internal An experiment for the search eval. Not public API: it can change in any release.
 */
final class WordRank
{
    /**
     * @param  list<ToolCard>  $tools
     * @return list<array{name: string, score: float}> highest score first, ties keep catalog order
     */
    public function rank(string $query, array $tools): array
    {
        $terms = Tokens::split($query);
        $scored = [];

        foreach ($tools as $index => $tool) {
            $score = $this->score($terms, $tool);
            if ($terms !== [] && $score <= 0) {
                continue;
            }
            $scored[] = ['name' => $tool->name, 'score' => (float) $score, 'index' => $index];
        }

        usort($scored, fn (array $left, array $right): int => $right['score'] <=> $left['score'] ?: $left['index'] <=> $right['index']);

        return array_map(fn (array $row): array => ['name' => $row['name'], 'score' => $row['score']], $scored);
    }

    /**
     * @param  list<string>  $terms
     */
    public function score(array $terms, ToolCard $tool): int
    {
        $name = mb_strtolower($tool->name);
        $description = mb_strtolower($tool->description);
        $schema = mb_strtolower($tool->schemaText());
        $score = ($terms !== [] && $terms === Tokens::split($tool->name)) ? 8 : 0;

        foreach ($terms as $term) {
            $score += str_contains($name, $term) ? 4 : 0;
            $score += str_contains($description, $term) ? 2 : 0;
            $score += str_contains($schema, $term) ? 1 : 0;
        }

        return $score;
    }
}
