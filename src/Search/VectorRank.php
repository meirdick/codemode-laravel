<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Search;

use InvalidArgumentException;

/**
 * Cosine similarity of a query vector against one vector per tool. The caller
 * supplies the vectors, so the embedding model stays outside this class.
 * Every tool is returned: a vector rank has no natural zero.
 *
 * @internal An experiment for the search eval. Not public API: it can change in any release.
 */
final class VectorRank
{
    /**
     * @param  list<float>  $query
     * @param  list<ToolCard>  $tools
     * @param  list<list<float>>  $vectors  same order as $tools
     * @return list<array{name: string, score: float}>
     */
    public function rank(array $query, array $tools, array $vectors): array
    {
        if (count($vectors) !== count($tools)) {
            throw new InvalidArgumentException('VectorRank needs one vector for each tool: '.count($tools).' tools, '.count($vectors).' vectors.');
        }

        $scored = [];

        foreach ($tools as $index => $tool) {
            $scored[] = [
                'name' => $tool->name,
                'score' => self::cosine($query, $vectors[$index] ?? throw new InvalidArgumentException("VectorRank has no vector at index {$index}.")),
                'index' => $index,
            ];
        }

        usort($scored, fn (array $left, array $right): int => $right['score'] <=> $left['score'] ?: $left['index'] <=> $right['index']);

        return array_map(fn (array $row): array => ['name' => $row['name'], 'score' => $row['score']], $scored);
    }

    /**
     * @param  list<array{name: string, score: float}>  $left
     * @param  list<array{name: string, score: float}>  $right
     * @return list<array{name: string, score: float}>
     */
    public static function hybrid(array $left, array $right): array
    {
        $scores = [];
        foreach ([$left, $right] as $ranked) {
            $values = array_column($ranked, 'score');
            $min = $values === [] ? 0.0 : min($values);
            $max = $values === [] ? 0.0 : max($values);
            $span = $max - $min;
            foreach ($ranked as $row) {
                $norm = $span <= 0.0 ? ($row['score'] > 0 ? 1.0 : 0.0) : ($row['score'] - $min) / $span;
                $scores[$row['name']] = ($scores[$row['name']] ?? 0.0) + $norm;
            }
        }

        $rows = [];
        foreach ($scores as $name => $score) {
            // A name of digits only is an int key of $scores: give it back as a string.
            $rows[] = ['name' => (string) $name, 'score' => $score];
        }
        usort($rows, fn (array $a, array $b): int => $b['score'] <=> $a['score'] ?: strcmp($a['name'], $b['name']));

        return $rows;
    }

    /**
     * @param  list<float>  $left
     * @param  list<float>  $right
     */
    public static function cosine(array $left, array $right): float
    {
        $dot = 0.0;
        $leftNorm = 0.0;
        $rightNorm = 0.0;
        if (count($left) !== count($right)) {
            throw new InvalidArgumentException('Vectors of different lengths: '.count($left).' and '.count($right).'.');
        }

        $count = count($left);

        for ($i = 0; $i < $count; $i++) {
            $dot += $left[$i] * $right[$i];
            $leftNorm += $left[$i] * $left[$i];
            $rightNorm += $right[$i] * $right[$i];
        }

        if ($leftNorm <= 0.0 || $rightNorm <= 0.0) {
            return 0.0;
        }

        return $dot / (sqrt($leftNorm) * sqrt($rightNorm));
    }
}
