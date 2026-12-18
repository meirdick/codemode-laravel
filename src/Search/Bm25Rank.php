<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Search;

/**
 * BM25 over the tool document (name, description, argument names). k1 1.2, b 0.75.
 * No network and no model. A zero score is left out, same as the word score.
 *
 * @internal An experiment for the search eval. Not public API: it can change in any release.
 */
final class Bm25Rank
{
    public function __construct(
        private readonly float $k1 = 1.2,
        private readonly float $b = 0.75,
    ) {}

    /**
     * @param  list<ToolCard>  $tools
     * @return list<array{name: string, score: float}>
     */
    public function rank(string $query, array $tools): array
    {
        $docs = [];
        $df = [];
        $lengths = [];

        foreach ($tools as $tool) {
            $tokens = Tokens::split($tool->document());
            $counts = array_count_values($tokens);
            $docs[] = $counts;
            $lengths[] = count($tokens);
            foreach (array_keys($counts) as $term) {
                $df[$term] = ($df[$term] ?? 0) + 1;
            }
        }

        $count = count($tools);
        $average = $count === 0 ? 0.0 : array_sum($lengths) / $count;
        $scored = [];

        foreach ($tools as $index => $tool) {
            $score = 0.0;
            foreach (array_count_values(Tokens::split($query)) as $term => $queryCount) {
                $tf = $docs[$index][$term] ?? 0;
                if ($tf === 0 || $average === 0.0) {
                    continue;
                }
                $idf = log((($count - $df[$term] + 0.5) / ($df[$term] + 0.5)) + 1);
                $norm = 1 - $this->b + $this->b * ($lengths[$index] / $average);
                $score += $idf * (($tf * ($this->k1 + 1)) / ($tf + $this->k1 * $norm)) * $queryCount;
            }
            if ($score <= 0) {
                continue;
            }
            $scored[] = ['name' => $tool->name, 'score' => $score, 'index' => $index];
        }

        usort($scored, fn (array $left, array $right): int => $right['score'] <=> $left['score'] ?: $left['index'] <=> $right['index']);

        return array_map(fn (array $row): array => ['name' => $row['name'], 'score' => $row['score']], $scored);
    }
}
