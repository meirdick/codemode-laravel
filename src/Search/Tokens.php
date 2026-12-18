<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Search;

/**
 * The same split laravel/mcp uses for search_tools: lowercase, then break on
 * every character that is not a letter or a digit. Underscores in list_orders
 * become two terms.
 *
 * @internal An experiment for the search eval. Not public API: it can change in any release.
 */
final class Tokens
{
    /**
     * @return list<string>
     */
    public static function split(string $text): array
    {
        $parts = preg_split('/[^\pL\pN]+/u', mb_strtolower($text)) ?: [];

        return array_values(array_filter($parts, fn (string $term): bool => $term !== ''));
    }
}
