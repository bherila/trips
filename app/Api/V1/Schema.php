<?php

namespace App\Api\V1;

/**
 * JSON Schemas for the operations. Input comes from the forms' own rules (fromRules), so an AI app
 * is told the limits the website has. Every object is closed.
 */
final class Schema
{
    /**
     * @param  array<string, array<string, mixed>>  $properties
     * @param  list<string>|null  $required  null means every property
     * @return array<string, mixed>
     */
    public static function object(array $properties, ?array $required = null): array
    {
        return ['type' => 'object', 'properties' => $properties === [] ? (object) [] : $properties, 'additionalProperties' => false]
            + (($required ??= array_keys($properties)) === [] ? [] : ['required' => $required]);
    }

    /** @return array<string, mixed> */
    public static function string(?string $description = null, bool $nullable = false): array
    {
        return self::described(['type' => $nullable ? ['string', 'null'] : 'string'], $description);
    }

    /** @return array<string, mixed> */
    public static function id(string $description): array
    {
        return self::described(['type' => 'string', 'minLength' => 26, 'maxLength' => 26, 'pattern' => '^[0-9A-Za-z]+$'], $description);
    }

    /** @return array<string, mixed> */
    public static function integer(?string $description = null, bool $nullable = false): array
    {
        return self::described(['type' => $nullable ? ['integer', 'null'] : 'integer'], $description);
    }

    /** @return array<string, mixed> */
    public static function boolean(?string $description = null): array
    {
        return self::described(['type' => 'boolean'], $description);
    }

    /**
     * @param  list<string>  $values
     * @return array<string, mixed>
     */
    public static function enum(array $values, ?string $description = null): array
    {
        return self::described(['type' => 'string', 'enum' => $values], $description);
    }

    /**
     * @param  array<string, mixed>  $items
     * @return array<string, mixed>
     */
    public static function list(array $items, ?string $description = null): array
    {
        return self::described(['type' => 'array', 'items' => $items], $description);
    }

    /**
     * The properties a form accepts, from its validation rules. A rule with no JSON Schema
     * equivalent is left to the form, which checks everything again.
     *
     * @param  array<string, mixed>  $rules  from a Form Request
     * @param  array<string, array<string, mixed>>  $more  description, enum and so on, by field
     * @return array<string, array<string, mixed>>
     */
    public static function fromRules(array $rules, array $more = []): array
    {
        $properties = [];
        foreach ($rules as $field => $set) {
            if (str_contains($field, '.')) {
                continue;
            }
            $names = array_filter((array) $set, is_string(...));
            $of = [];
            foreach ($names as $rule) {
                [$name, $value] = explode(':', $rule, 2) + [1 => ''];
                $of[$name] = $value;
            }
            $type = match (true) {
                isset($of['integer']) => 'integer',
                isset($of['boolean']) => 'boolean',
                isset($of['array']) => 'array',
                default => 'string',
            };
            $schema = ['type' => isset($of['nullable']) ? [$type, 'null'] : $type];
            foreach (['string' => ['min' => 'minLength', 'max' => 'maxLength'], 'integer' => ['min' => 'minimum', 'max' => 'maximum'], 'array' => ['max' => 'maxItems']][$type] ?? [] as $rule => $keyword) {
                if (isset($of[$rule])) {
                    $schema[$keyword] = (int) $of[$rule];
                }
            }
            $schema += match ($of['date_format'] ?? null) {
                'Y-m-d' => ['pattern' => '^\d{4}-\d{2}-\d{2}$'],
                'H:i' => ['pattern' => '^\d{2}:\d{2}$'],
                default => [],
            };
            if ($type === 'array') {
                $schema['items'] = self::id('An id.');
            }
            $properties[$field] = $schema;
        }

        return array_replace_recursive($properties, $more);
    }

    /**
     * The fields a form cannot do without.
     *
     * @param  array<string, mixed>  $rules
     * @return list<string>
     */
    public static function required(array $rules): array
    {
        return array_keys(array_filter($rules, fn (mixed $set): bool => in_array('required', (array) $set, true)));
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private static function described(array $schema, ?string $description): array
    {
        return $description === null ? $schema : $schema + ['description' => $description];
    }
}
