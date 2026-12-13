<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Bridge;

use stdClass;

/**
 * Checks the arguments of one call against the tool's input schema with
 * JSON types (SPEC.md rule 14.19): "7" is not an integer, and a key that the
 * schema forbids is refused.
 *
 * The arguments have the shape of rule 5.2 (Json::decodeArguments()): the
 * top level is an object; inside, stdClass and an array with string keys
 * are objects, a list is an array. So {} and [] stay apart.
 *
 * Checked keywords: the boolean schemas true and false, type (also a list),
 * nullable, enum, const, $ref to a part of the same schema ("#",
 * "#/$defs/...", "#/definitions/..."), allOf, anyOf, oneOf, not, if, then,
 * else, properties, patternProperties, additionalProperties,
 * unevaluatedProperties, required, minProperties, maxProperties,
 * propertyNames, dependentRequired, dependentSchemas, dependencies, items
 * (a schema or a list), prefixItems, additionalItems, contains, minContains,
 * maxContains, minItems, maxItems, uniqueItems, minimum, maximum,
 * exclusiveMinimum, exclusiveMaximum, multipleOf, minLength, maxLength,
 * pattern.
 *
 * Keywords that only annotate (title, description, default, examples,
 * format, $schema, $id, $comment, $defs, ...) and keys that are not JSON
 * Schema keywords are ignored, as JSON Schema says. A keyword that
 * constrains a value and that this class cannot check (unevaluatedItems,
 * $dynamicRef, $recursiveRef, a $ref to another document or an anchor, a
 * $ref cycle, a pattern that PCRE cannot compile) is listed in unchecked();
 * the bridge reports it and the tool validates that part.
 */
final class SchemaCheck
{
    /** Rule 14.19: a mismatch names at most 5 fields. */
    public const MAX_ERRORS = 5;

    /** Keywords that constrain a value and that this class does not check. */
    public const NOT_CHECKED = ['unevaluatedItems', '$dynamicRef', '$recursiveRef'];

    /** @var list<string> */
    private array $errors = [];

    /** True when one error is null in an optional field. */
    private bool $nullForOptional = false;

    /** @var array<string, true> */
    private array $unchecked = [];

    /** @var array<string, mixed> */
    private array $root = [];

    /** @var array<string, string|false> pattern => PCRE text, false when it does not compile */
    private static array $patterns = [];

    /**
     * @param  array<string, mixed>  $schema
     * @param  array<array-key, mixed>  $arguments
     * @return list<string> at most 5 messages; empty when the arguments match
     */
    public function errors(array $schema, array $arguments): array
    {
        $this->errors = [];
        $this->nullForOptional = false;
        $this->unchecked = [];
        $this->root = $schema;

        $this->check($schema, $arguments, '', false, true, '', []);

        return array_slice($this->errors, 0, self::MAX_ERRORS);
    }

    public function nullForOptional(): bool
    {
        return $this->nullForOptional;
    }

    /**
     * The parts of the schema that the last errors() call could not check,
     * each as "<schema path> <keyword>".
     *
     * @return list<string>
     */
    public function unchecked(): array
    {
        return array_keys($this->unchecked);
    }

    /**
     * True when the schema lets a field be null.
     *
     * @param  array<string, mixed>|mixed  $schema
     * @param  array<string, mixed>|null  $root  the whole input schema, for $ref
     */
    /**
     * The top-level argument keys that the schema does not list (rule
     * 14.27, the unknown-key hint). Only for a schema that lists its
     * properties and says nothing more about other keys: no
     * additionalProperties, unevaluatedProperties or patternProperties, and
     * no allOf, anyOf, oneOf, $ref, if or dependentSchemas that could add
     * properties. Else the list is empty. Such keys pass the check of
     * errors(): JSON Schema allows them.
     *
     * @param  array<string, mixed>  $schema
     * @param  array<array-key, mixed>  $arguments
     * @return list<string>
     */
    public static function unknownKeys(array $schema, array $arguments): array
    {
        $properties = $schema['properties'] ?? null;

        if ($properties instanceof stdClass) {
            $properties = get_object_vars($properties);
        }

        if (! is_array($properties) || $properties === []) {
            return [];
        }

        foreach (['additionalProperties', 'unevaluatedProperties', 'patternProperties', 'allOf', 'anyOf', 'oneOf', '$ref', '$dynamicRef', 'if', 'dependentSchemas', 'dependencies'] as $keyword) {
            if (array_key_exists($keyword, $schema)) {
                return [];
            }
        }

        $unknown = [];

        foreach (array_keys($arguments) as $key) {
            if (! array_key_exists((string) $key, $properties)) {
                $unknown[] = (string) $key;
            }
        }

        return $unknown;
    }

    public static function allowsNull(mixed $schema, ?array $root = null, int $depth = 0): bool
    {
        $schema = self::map($schema) ?? $schema;

        if ($schema === false) {
            return false;
        }

        if (! is_array($schema) || $depth > 32) {
            return true;
        }

        if (($schema['nullable'] ?? false) === true) {
            return true;
        }

        $allows = true;

        if (is_string($schema['$ref'] ?? null) && $root !== null) {
            $target = self::pointer($root, $schema['$ref']);
            $allows = $target === null || self::allowsNull($target, $root, $depth + 1);
        }

        if (array_key_exists('const', $schema)) {
            $allows = $allows && $schema['const'] === null;
        }

        if (is_array($schema['enum'] ?? null)) {
            $allows = $allows && in_array(null, $schema['enum'], true);
        }

        if (array_key_exists('type', $schema)) {
            $allows = $allows && in_array('null', (array) $schema['type'], true);
        }

        foreach (self::list($schema['allOf'] ?? null) as $branch) {
            $allows = $allows && self::allowsNull($branch, $root, $depth + 1);
        }

        foreach (['anyOf', 'oneOf'] as $key) {
            $branches = self::list($schema[$key] ?? null);

            if ($branches !== []) {
                $any = false;

                foreach ($branches as $branch) {
                    $any = $any || self::allowsNull($branch, $root, $depth + 1);
                }

                $allows = $allows && $any;
            }
        }

        return $allows;
    }

    /**
     * @param  list<string>  $refs  the $ref values followed at this place of the value, to stop a cycle
     */
    private function check(mixed $schema, mixed $value, string $field, bool $optional, bool $top, string $at, array $refs): void
    {
        if (count($this->errors) >= self::MAX_ERRORS) {
            return;
        }

        if ($schema === true) {
            return;
        }

        if ($schema === false) {
            $this->fail($field, 'is not allowed.', $value, $optional);

            return;
        }

        $schema = self::map($schema);

        if ($schema === null) {
            return;
        }

        if ($value === null && ($schema['nullable'] ?? false) === true) {
            return;
        }

        foreach (self::NOT_CHECKED as $keyword) {
            if (array_key_exists($keyword, $schema)) {
                $this->skip($at, $keyword);
            }
        }

        if (is_string($schema['$ref'] ?? null)) {
            $ref = $schema['$ref'];
            $target = self::pointer($this->root, $ref);

            if ($target === null) {
                $this->skip($at, "\$ref ({$ref})");
            } elseif (in_array($ref, $refs, true)) {
                $this->skip($at, "\$ref ({$ref}, a cycle)");
            } else {
                $this->check($target, $value, $field, $optional, $top, $this->at($at, '$ref'), [...$refs, $ref]);
            }
        }

        $types = array_values(array_filter((array) ($schema['type'] ?? []), 'is_string'));

        if ($types !== [] && ! $this->hasType($types, $value, $top)) {
            $this->fail($field, 'must be '.$this->describe($types).', got '.$this->kind($value, $top).'.', $value, $optional);

            return;
        }

        if (is_array($schema['enum'] ?? null) && ! $this->inEnum($value, $schema['enum'])) {
            $this->fail($field, 'must be one of: '.implode(', ', array_map($this->json(...), array_slice($schema['enum'], 0, 20))).(count($schema['enum']) > 20 ? ', ...' : '').'.', $value, $optional);
        }

        if (array_key_exists('const', $schema) && ! $this->same($value, $schema['const'])) {
            $this->fail($field, 'must be '.$this->json($schema['const']).'.', $value, $optional);
        }

        $this->applicators($schema, $value, $field, $optional, $top, $at, $refs);

        match (true) {
            is_int($value) || is_float($value) => $this->checkNumber($schema, $value, $field),
            is_string($value) => $this->checkString($schema, $value, $field, $at),
            $this->isObject($value, $top) => $this->checkObject($schema, $value instanceof stdClass ? get_object_vars($value) : $value, $field, $at, $refs, $top),
            is_array($value) => $this->checkArray($schema, $value, $field, $at),
            default => null,
        };
    }

    /**
     * allOf, anyOf, oneOf, not, if/then/else.
     *
     * @param  array<array-key, mixed>  $schema
     * @param  list<string>  $refs
     */
    private function applicators(array $schema, mixed $value, string $field, bool $optional, bool $top, string $at, array $refs): void
    {
        foreach (self::list($schema['allOf'] ?? null) as $index => $branch) {
            $this->check($branch, $value, $field, $optional, $top, $this->at($at, "allOf.{$index}"), $refs);
        }

        $anyOf = self::list($schema['anyOf'] ?? null);

        if ($anyOf !== [] && $this->matching($anyOf, $value, $top, $this->at($at, 'anyOf'), $refs, 1) === 0) {
            $this->fail($field, 'does not match any of its allowed types.', $value, $optional);
        }

        $oneOf = self::list($schema['oneOf'] ?? null);

        if ($oneOf !== []) {
            $count = $this->matching($oneOf, $value, $top, $this->at($at, 'oneOf'), $refs, 2);

            if ($count === 0) {
                $this->fail($field, 'does not match any of its allowed types.', $value, $optional);
            } elseif ($count > 1) {
                $this->fail($field, 'matches more than one of its allowed types; it must match exactly one.', $value, $optional);
            }
        }

        if (array_key_exists('not', $schema) && $this->matches($schema['not'], $value, $top, $this->at($at, 'not'), $refs)) {
            $this->fail($field, 'has a value that its schema forbids.', $value, $optional);
        }

        if (array_key_exists('if', $schema)) {
            $branch = $this->matches($schema['if'], $value, $top, $this->at($at, 'if'), $refs) ? 'then' : 'else';

            if (array_key_exists($branch, $schema)) {
                $this->check($schema[$branch], $value, $field, $optional, $top, $this->at($at, $branch), $refs);
            }
        }
    }

    /**
     * The number of branches that the value matches, up to $stop.
     *
     * @param  list<mixed>  $branches
     * @param  list<string>  $refs
     */
    private function matching(array $branches, mixed $value, bool $top, string $at, array $refs, int $stop): int
    {
        $count = 0;

        foreach ($branches as $index => $branch) {
            if ($this->matches($branch, $value, $top, "{$at}.{$index}", $refs) && ++$count >= $stop) {
                break;
            }
        }

        return $count;
    }

    /**
     * @param  list<string>  $refs
     */
    private function matches(mixed $schema, mixed $value, bool $top, string $at, array $refs): bool
    {
        $check = new self;
        $check->root = $this->root;
        $check->check($schema, $value, 'value', false, $top, $at, $refs);
        $this->unchecked += $check->unchecked;

        return $check->errors === [];
    }

    /**
     * @param  array<array-key, mixed>  $schema
     */
    private function checkNumber(array $schema, int|float $value, string $field): void
    {
        if (is_numeric($schema['minimum'] ?? null) && $value < $schema['minimum']) {
            $this->fail($field, "must be at least {$schema['minimum']}.");
        }

        if (is_numeric($schema['maximum'] ?? null) && $value > $schema['maximum']) {
            $this->fail($field, "must be at most {$schema['maximum']}.");
        }

        if (is_numeric($schema['exclusiveMinimum'] ?? null) && $value <= $schema['exclusiveMinimum']) {
            $this->fail($field, "must be greater than {$schema['exclusiveMinimum']}.");
        }

        if (is_numeric($schema['exclusiveMaximum'] ?? null) && $value >= $schema['exclusiveMaximum']) {
            $this->fail($field, "must be less than {$schema['exclusiveMaximum']}.");
        }

        if (is_numeric($schema['multipleOf'] ?? null) && $schema['multipleOf'] > 0) {
            $ratio = $value / $schema['multipleOf'];

            if (abs($ratio - round($ratio)) > 1e-9) {
                $this->fail($field, "must be a multiple of {$schema['multipleOf']}.");
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $schema
     */
    private function checkString(array $schema, string $value, string $field, string $at): void
    {
        $length = mb_strlen($value, 'UTF-8');

        if (is_int($schema['minLength'] ?? null) && $length < $schema['minLength']) {
            $this->fail($field, "must have at least {$schema['minLength']} characters.");
        }

        if (is_int($schema['maxLength'] ?? null) && $length > $schema['maxLength']) {
            $this->fail($field, "must have at most {$schema['maxLength']} characters.");
        }

        if (is_string($schema['pattern'] ?? null)) {
            $matches = $this->search($schema['pattern'], $value, $at, 'pattern');

            if ($matches === false) {
                $this->fail($field, "must match the pattern {$schema['pattern']}.");
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $schema
     * @param  array<array-key, mixed>  $items
     * @param  list<string>  $refs
     */
    private function checkObject(array $schema, array $items, string $field, string $at, array $refs, bool $top): void
    {
        $properties = self::map($schema['properties'] ?? null) ?? [];
        $patterns = self::map($schema['patternProperties'] ?? null) ?? [];
        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];
        $hasExtra = array_key_exists('additionalProperties', $schema);

        foreach ($required as $key) {
            if (is_string($key) && ! array_key_exists($key, $items)) {
                $this->fail($this->path($field, $key), 'is required.');
            }
        }

        if (is_int($schema['minProperties'] ?? null) && count($items) < $schema['minProperties']) {
            $this->fail($field, "must have at least {$schema['minProperties']} keys.");
        }

        if (is_int($schema['maxProperties'] ?? null) && count($items) > $schema['maxProperties']) {
            $this->fail($field, "must have at most {$schema['maxProperties']} keys.");
        }

        foreach ($items as $key => $item) {
            $key = (string) $key;
            $path = $this->path($field, $key);
            $known = false;

            if (array_key_exists($key, $properties)) {
                $known = true;
                $this->check($properties[$key], $item, $path, ! in_array($key, $required, true), false, $this->at($at, "properties.{$key}"), []);
            }

            foreach ($patterns as $pattern => $sub) {
                if ($this->search((string) $pattern, $key, $at, "patternProperties ({$pattern})") === true) {
                    $known = true;
                    $this->check($sub, $item, $path, true, false, $this->at($at, "patternProperties.{$pattern}"), []);
                }
            }

            if ($known || ! $hasExtra) {
                continue;
            }

            if ($schema['additionalProperties'] === false) {
                $this->fail($path, 'is not allowed. Allowed keys: '.$this->allowed($properties).'.');
            } else {
                $this->check($schema['additionalProperties'], $item, $path, true, false, $this->at($at, 'additionalProperties'), []);
            }
        }

        if (array_key_exists('propertyNames', $schema)) {
            foreach (array_keys($items) as $key) {
                if (! $this->matches($schema['propertyNames'], (string) $key, false, $this->at($at, 'propertyNames'), [])) {
                    $this->fail($this->path($field, (string) $key), 'is not an allowed key name.');
                }
            }
        }

        // The object as one value for a sub-schema: a stdClass inside, so that keys "0", "1" stay an object.
        $whole = $top ? $items : (object) $items;

        $this->dependencies($schema, $items, $whole, $field, $at, $refs, $top);

        if (array_key_exists('unevaluatedProperties', $schema)) {
            $evaluated = $this->evaluated($schema, $items, $whole, $top, $refs, 0);

            foreach ($items as $key => $item) {
                $key = (string) $key;

                if (isset($evaluated[$key])) {
                    continue;
                }

                if ($schema['unevaluatedProperties'] === false) {
                    $this->fail($this->path($field, $key), 'is not allowed. Allowed keys: '.$this->allowed($properties).'.');
                } else {
                    $this->check($schema['unevaluatedProperties'], $item, $this->path($field, $key), true, false, $this->at($at, 'unevaluatedProperties'), []);
                }
            }
        }
    }

    /**
     * dependentRequired, dependentSchemas and the draft-07 dependencies.
     *
     * @param  array<array-key, mixed>  $schema
     * @param  array<array-key, mixed>  $items
     * @param  array<array-key, mixed>|stdClass  $whole
     * @param  list<string>  $refs
     */
    private function dependencies(array $schema, array $items, array|stdClass $whole, string $field, string $at, array $refs, bool $top): void
    {
        $lists = self::map($schema['dependentRequired'] ?? null) ?? [];
        $schemas = self::map($schema['dependentSchemas'] ?? null) ?? [];

        foreach (self::map($schema['dependencies'] ?? null) ?? [] as $key => $dependency) {
            if (is_array($dependency) && array_is_list($dependency) && $dependency !== []) {
                $lists[$key] = $dependency;
            } else {
                $schemas[$key] = $dependency;
            }
        }

        foreach ($lists as $key => $needed) {
            if (! array_key_exists((string) $key, $items) || ! is_array($needed)) {
                continue;
            }

            foreach ($needed as $other) {
                if (is_string($other) && ! array_key_exists($other, $items)) {
                    $this->fail($this->path($field, $other), "is required when {$key} is set.");
                }
            }
        }

        foreach ($schemas as $key => $sub) {
            if (array_key_exists((string) $key, $items)) {
                $this->check($sub, $whole, $field, false, $top, $this->at($at, "dependentSchemas.{$key}"), $refs);
            }
        }
    }

    /**
     * The keys of an object that the schema evaluates at this place, for
     * unevaluatedProperties.
     *
     * @param  array<array-key, mixed>  $items
     * @param  array<array-key, mixed>|stdClass  $whole
     * @param  list<string>  $refs
     * @return array<string, true>
     */
    private function evaluated(mixed $schema, array $items, array|stdClass $whole, bool $top, array $refs, int $depth): array
    {
        $schema = self::map($schema);

        if ($schema === null || $depth > 32) {
            return [];
        }

        // additionalProperties evaluates every key; so does unevaluatedProperties of a sub-schema.
        if (array_key_exists('additionalProperties', $schema) || ($depth > 0 && array_key_exists('unevaluatedProperties', $schema))) {
            return array_fill_keys(array_map('strval', array_keys($items)), true);
        }

        $keys = [];

        foreach (array_keys(self::map($schema['properties'] ?? null) ?? []) as $key) {
            if (array_key_exists($key, $items)) {
                $keys[(string) $key] = true;
            }
        }

        foreach (array_keys(self::map($schema['patternProperties'] ?? null) ?? []) as $pattern) {
            foreach (array_keys($items) as $key) {
                if ($this->search((string) $pattern, (string) $key, '', "patternProperties ({$pattern})") === true) {
                    $keys[(string) $key] = true;
                }
            }
        }

        $branches = self::list($schema['allOf'] ?? null);

        if (is_string($schema['$ref'] ?? null) && ($target = self::pointer($this->root, $schema['$ref'])) !== null && ! in_array($schema['$ref'], $refs, true)) {
            $keys += $this->evaluated($target, $items, $whole, $top, [...$refs, $schema['$ref']], $depth + 1);
        }

        foreach ([...self::list($schema['anyOf'] ?? null), ...self::list($schema['oneOf'] ?? null)] as $branch) {
            if ($this->matches($branch, $whole, $top, '', $refs)) {
                $branches[] = $branch;
            }
        }

        if (array_key_exists('if', $schema)) {
            if ($this->matches($schema['if'], $whole, $top, '', $refs)) {
                $branches[] = $schema['if'];
                $branches[] = $schema['then'] ?? true;
            } else {
                $branches[] = $schema['else'] ?? true;
            }
        }

        foreach (self::map($schema['dependentSchemas'] ?? null) ?? [] as $key => $sub) {
            if (array_key_exists((string) $key, $items)) {
                $branches[] = $sub;
            }
        }

        foreach ($branches as $branch) {
            $keys += $this->evaluated($branch, $items, $whole, $top, $refs, $depth + 1);
        }

        return $keys;
    }

    /**
     * @param  array<array-key, mixed>  $schema
     * @param  list<mixed>  $value
     */
    private function checkArray(array $schema, array $value, string $field, string $at): void
    {
        if (is_int($schema['minItems'] ?? null) && count($value) < $schema['minItems']) {
            $this->fail($field, "must have at least {$schema['minItems']} items.");
        }

        if (is_int($schema['maxItems'] ?? null) && count($value) > $schema['maxItems']) {
            $this->fail($field, "must have at most {$schema['maxItems']} items.");
        }

        if (($schema['uniqueItems'] ?? false) === true && count(array_unique(array_map($this->json(...), $value))) < count($value)) {
            $this->fail($field, 'must not have duplicate items.');
        }

        // prefixItems (2020-12) or a list in items (draft-07): one schema per position.
        $items = $schema['items'] ?? null;
        $tuple = self::list($schema['prefixItems'] ?? null);
        $rest = $items;

        if ($tuple === [] && is_array($items) && $items !== [] && array_is_list($items)) {
            $tuple = $items;
            $rest = $schema['additionalItems'] ?? null;
        }

        foreach ($value as $index => $item) {
            $sub = $index < count($tuple) ? $tuple[$index] : $rest;

            if ($sub !== null) {
                $this->check($sub, $item, $this->path($field, (string) $index), false, false, $this->at($at, 'items'), []);
            }
        }

        if (array_key_exists('contains', $schema)) {
            $count = 0;

            foreach ($value as $item) {
                $count += $this->matches($schema['contains'], $item, false, $this->at($at, 'contains'), []) ? 1 : 0;
            }

            $min = is_int($schema['minContains'] ?? null) ? $schema['minContains'] : 1;

            if ($count < $min) {
                $this->fail($field, "must have at least {$min} ".($min === 1 ? 'item' : 'items').' that match its "contains" schema.');
            }

            if (is_int($schema['maxContains'] ?? null) && $count > $schema['maxContains']) {
                $this->fail($field, "must have at most {$schema['maxContains']} items that match its \"contains\" schema.");
            }
        }
    }

    /**
     * @param  list<string>  $types
     */
    private function hasType(array $types, mixed $value, bool $top): bool
    {
        foreach ($types as $type) {
            $matches = match ($type) {
                'string' => is_string($value),
                'integer' => is_int($value) || (is_float($value) && is_finite($value) && floor($value) === $value),
                'number' => is_int($value) || is_float($value),
                'boolean' => is_bool($value),
                'null' => $value === null,
                'array' => is_array($value) && ! $top && array_is_list($value),
                'object' => $this->isObject($value, $top),
                default => true,
            };

            if ($matches) {
                return true;
            }
        }

        return false;
    }

    /**
     * Rule 5.2: the top level is an object; inside, stdClass and an array
     * with string keys are objects.
     */
    private function isObject(mixed $value, bool $top): bool
    {
        return $value instanceof stdClass || (is_array($value) && ($top || ! array_is_list($value)));
    }

    private function kind(mixed $value, bool $top): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => 'a boolean',
            is_int($value), is_float($value) => 'a number',
            is_string($value) => 'a string',
            $this->isObject($value, $top) => 'an object',
            default => 'an array',
        };
    }

    /**
     * @param  list<string>  $types
     */
    private function describe(array $types): string
    {
        return implode(' or ', array_map(fn (string $type): string => match ($type) {
            'integer', 'array', 'object' => "an {$type}",
            'null' => 'null',
            default => "a {$type}",
        }, $types));
    }

    /**
     * @param  array<array-key, mixed>  $enum
     */
    private function inEnum(mixed $value, array $enum): bool
    {
        foreach ($enum as $item) {
            if ($this->same($value, $item)) {
                return true;
            }
        }

        return false;
    }

    /**
     * JSON equality: 1 and 1.0 are the same number.
     */
    private function same(mixed $a, mixed $b): bool
    {
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return $a == $b;
        }

        if ($a instanceof stdClass) {
            $a = get_object_vars($a);
        }

        if ($b instanceof stdClass) {
            $b = get_object_vars($b);
        }

        if (is_array($a) && is_array($b)) {
            if (count($a) !== count($b)) {
                return false;
            }

            foreach ($a as $key => $item) {
                if (! array_key_exists($key, $b) || ! $this->same($item, $b[$key])) {
                    return false;
                }
            }

            return true;
        }

        return $a === $b;
    }

    /**
     * True or false for a pattern match. Null when PCRE cannot compile the
     * pattern; then the part is unchecked.
     */
    private function search(string $pattern, string $subject, string $at, string $keyword): ?bool
    {
        $regex = self::$patterns[$pattern] ??= self::regex($pattern);

        if ($regex === false) {
            $this->skip($at, $keyword);

            return null;
        }

        $result = @preg_match($regex, $subject);

        if ($result === false) {
            $this->skip($at, $keyword);

            return null;
        }

        return $result === 1;
    }

    /**
     * The PCRE text of an ECMA-262 pattern, or false when it does not
     * compile. An unescaped / is escaped for the delimiter. D: $ matches only
     * at the end, as in JavaScript.
     */
    private static function regex(string $pattern): string|false
    {
        $out = '';
        $length = strlen($pattern);

        for ($i = 0; $i < $length; $i++) {
            $char = $pattern[$i];

            if ($char === '\\' && $i + 1 < $length) {
                $out .= $char.$pattern[++$i];

                continue;
            }

            $out .= $char === '/' ? '\/' : $char;
        }

        $regex = '/'.$out.'/uD';

        return @preg_match($regex, '') === false ? false : $regex;
    }

    /**
     * The part of the root schema that a local $ref names, or null for a
     * reference that this class does not follow.
     *
     * @param  array<array-key, mixed>  $root
     * @return array<array-key, mixed>|bool|null
     */
    private static function pointer(array $root, string $ref): array|bool|null
    {
        if ($ref === '#') {
            return $root;
        }

        if (! str_starts_with($ref, '#/')) {
            return null;
        }

        $node = $root;

        foreach (explode('/', substr($ref, 2)) as $part) {
            $part = str_replace(['~1', '~0'], ['/', '~'], rawurldecode($part));
            $node = self::map($node);

            if ($node === null || ! array_key_exists($part, $node)) {
                return null;
            }

            $node = $node[$part];
        }

        if (is_bool($node)) {
            return $node;
        }

        return self::map($node);
    }

    /**
     * A schema object or a map of schemas as an array; null for any other value.
     *
     * @return array<array-key, mixed>|null
     */
    private static function map(mixed $value): ?array
    {
        return match (true) {
            $value instanceof stdClass => get_object_vars($value),
            is_array($value) => $value,
            default => null,
        };
    }

    /**
     * @return list<mixed>
     */
    private static function list(mixed $value): array
    {
        return is_array($value) && array_is_list($value) ? $value : [];
    }

    /**
     * @param  array<array-key, mixed>  $properties
     */
    private function allowed(array $properties): string
    {
        return array_keys($properties) === [] ? 'none' : implode(', ', array_map('strval', array_keys($properties)));
    }

    private function skip(string $at, string $keyword): void
    {
        $this->unchecked[($at === '' ? '' : "{$at} ").$keyword] = true;
    }

    private function fail(string $field, string $message, mixed $value = 0, bool $optional = false): void
    {
        if ($value === null && $optional) {
            $this->nullForOptional = true;
        }

        $this->errors[] = $field === '' ? "The arguments {$message}" : "The field {$field} {$message}";
    }

    private function path(string $field, string $key): string
    {
        return $field === '' ? $key : "{$field}.{$key}";
    }

    private function at(string $at, string $key): string
    {
        return $at === '' ? $key : "{$at}.{$key}";
    }

    private function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
