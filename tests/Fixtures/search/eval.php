<?php

declare(strict_types=1);

/*
 * Compare the word score, BM25, a local embedding, and a hybrid on the
 * labeled catalog. From packages/laravel:
 *   php tests/Fixtures/search/eval.php
 *
 * The embedding step calls Ollama (nomic-embed-text) when it is installed.
 * Without it, the table has the two lexical rankers only.
 */

require dirname(__DIR__, 3).'/vendor/autoload.php';
require __DIR__.'/catalog.php';

use CodeMode\Laravel\Search\Bm25Rank;
use CodeMode\Laravel\Search\ToolCard;
use CodeMode\Laravel\Search\VectorRank;
use CodeMode\Laravel\Search\WordRank;

$catalog = searchCatalog();
$tools = $catalog['tools'];
$queries = $catalog['queries'];
$word = new WordRank;
$bm25 = new Bm25Rank;
$vectors = embedCatalog($tools);

$rankers = [
    'word' => fn (string $q): array => $word->rank($q, $tools),
    'bm25' => fn (string $q): array => $bm25->rank($q, $tools),
];
if ($vectors !== null) {
    $vector = new VectorRank;
    $rankers['vector'] = fn (string $q): array => $vector->rank(embedOne($q), $tools, $vectors);
    $rankers['hybrid'] = fn (string $q): array => VectorRank::hybrid($bm25->rank($q, $tools), $vector->rank(embedOne($q), $tools, $vectors));
}

$byTool = [];
foreach ($tools as $tool) {
    $byTool[$tool->name] = $tool;
}

if (($argv[1] ?? '') === 'packs') {
    $out = [];
    foreach ($queries as $query) {
        if ($query['kind'] === 'lexical' && ! in_array($query['q'], ['list orders', 'top products'], true)) {
            continue;
        }
        $cells = [];
        foreach (['word', 'vector', 'hybrid'] as $name) {
            if (! isset($rankers[$name])) {
                continue;
            }
            $names = array_column($rankers[$name]($query['q']), 'name');
            foreach ([6144 => '6k', 16384 => '16k'] as $budget => $label) {
                $packed = packNames($names, $tools, $budget);
                $lines = [];
                foreach ($packed as $toolName) {
                    $tool = $byTool[$toolName];
                    $args = $tool->arguments === [] ? '' : ' Arguments: '.implode(', ', $tool->arguments).'.';
                    $lines[] = $tool->name.': '.$tool->description.$args;
                }
                $cells[] = [
                    'ranker' => $name,
                    'budget' => $label,
                    'gold_in' => in_array($query['gold'], $packed, true),
                    'tools' => $packed,
                    'lines' => $lines,
                ];
            }
        }
        $out[] = ['q' => $query['q'], 'gold' => $query['gold'], 'kind' => $query['kind'], 'cells' => $cells];
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE);
    exit;
}

$kinds = ['lexical', 'paraphrase', 'lookalike'];
$hits = [];
$misses = [];
foreach ($rankers as $name => $rank) {
    foreach ($kinds as $kind) {
        $hits[$name][$kind] = ['n' => 0, 'at1' => 0, 'at5' => 0, 'pack6' => 0, 'pack16' => 0];
    }
}

foreach ($queries as $query) {
    foreach ($rankers as $name => $rank) {
        $ranked = $rank($query['q']);
        $names = array_column($ranked, 'name');
        $at = array_search($query['gold'], $names, true);
        $row = &$hits[$name][$query['kind']];
        $row['n']++;
        $row['at1'] += $at === 0 ? 1 : 0;
        $row['at5'] += $at !== false && $at < 5 ? 1 : 0;
        $row['pack6'] += inPack($names, $tools, $query['gold'], 6144) ? 1 : 0;
        $row['pack16'] += inPack($names, $tools, $query['gold'], 16384) ? 1 : 0;
        unset($row);
        if ($at === false || $at > 0) {
            $misses[$name][$query['kind']][] = $query['q'].' -> '.(string) ($names[0] ?? 'none').' (gold '.$query['gold'].')';
        }
    }
}

echo 'tools '.count($tools).', queries '.count($queries)."\n";
echo "pack6 / pack16 = the gold tool is among the signatures that fill 6144 or 16384 bytes, at about 900 bytes plus the description\n\n";
printf("%-8s %-12s %5s %5s %6s %6s\n", 'ranker', 'kind', 'hit1', 'hit5', 'pack6', 'pack16');
foreach ($rankers as $name => $rank) {
    foreach ($kinds as $kind) {
        $row = $hits[$name][$kind];
        printf("%-8s %-12s %4d%% %4d%% %5d%% %5d%%\n", $name, $kind, pct($row['at1'], $row['n']), pct($row['at5'], $row['n']), pct($row['pack6'], $row['n']), pct($row['pack16'], $row['n']));
    }
}

echo "\nMisses at hit@1, up to 4 per cell:\n";
foreach ($misses as $name => $byKind) {
    foreach ($byKind as $kind => $lines) {
        echo "{$name} {$kind}\n";
        foreach (array_slice($lines, 0, 4) as $line) {
            echo "  {$line}\n";
        }
    }
}

/**
 * @param  list<string>  $names
 * @param  list<ToolCard>  $tools
 */
/**
 * @param  list<ToolCard>  $tools
 * @return array<string, int>
 */
function signatureCost(array $tools): array
{
    $byName = [];
    foreach ($tools as $tool) {
        $byName[$tool->name] = 900 + strlen($tool->description) + (12 * count($tool->arguments));
    }

    return $byName;
}

/**
 * @param  list<string>  $names
 * @param  list<ToolCard>  $tools
 * @return list<string>
 */
function packNames(array $names, array $tools, int $budget): array
{
    $byName = signatureCost($tools);
    $used = 0;
    $packed = [];
    foreach ($names as $name) {
        $cost = $byName[$name] ?? 900;
        if ($used + $cost > $budget && $used > 0) {
            break;
        }
        $packed[] = $name;
        $used += $cost;
    }

    return $packed;
}

/**
 * @param  list<string>  $names
 * @param  list<ToolCard>  $tools
 */
function inPack(array $names, array $tools, string $gold, int $budget): bool
{
    return in_array($gold, packNames($names, $tools, $budget), true);
}

function pct(int $hits, int $n): int
{
    return $n === 0 ? 0 : (int) round(100 * $hits / $n);
}

/**
 * @param  list<ToolCard>  $tools
 * @return list<list<float>>|null
 */
function embedCatalog(array $tools): ?array
{
    $texts = array_map(fn (ToolCard $tool): string => $tool->document(), $tools);
    $vectors = ollamaEmbed($texts);

    return $vectors;
}

/**
 * @return list<float>
 */
function embedOne(string $text): array
{
    $vectors = ollamaEmbed([$text]);

    return $vectors[0] ?? [];
}

/**
 * @param  list<string>  $texts
 * @return list<list<float>>|null
 */
function ollamaEmbed(array $texts): ?array
{
    static $cache = [];
    $missing = [];
    foreach ($texts as $text) {
        if (! isset($cache[$text])) {
            $missing[] = $text;
        }
    }
    if ($missing !== []) {
        $payload = json_encode(['model' => 'nomic-embed-text', 'input' => array_values($missing)]);
        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\n",
            'content' => $payload,
            'timeout' => 120,
            'ignore_errors' => true,
        ]]);
        $body = @file_get_contents('http://127.0.0.1:11434/api/embed', false, $context);
        $decoded = is_string($body) ? json_decode($body, true) : null;
        $embeddings = is_array($decoded) ? ($decoded['embeddings'] ?? null) : null;
        if (! is_array($embeddings) || count($embeddings) !== count($missing)) {
            fwrite(STDERR, "vector ranker skipped: nomic-embed-text is not available\n");

            return null;
        }
        foreach ($missing as $index => $text) {
            $cache[$text] = $embeddings[$index];
        }
    }

    return array_map(fn (string $text): array => $cache[$text], $texts);
}
