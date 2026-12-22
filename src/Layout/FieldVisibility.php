<?php

declare(strict_types=1);

namespace Noerd\Layout;

/**
 * The `showIf` / `showIfNot` conditions of a layout entry, for the browser and the server.
 */
final class FieldVisibility
{
    /**
     * The conditions as data the browser evaluates, combined with AND.
     *
     * @param  array<string, mixed>  $entry
     * @return list<array{path: string, value: string|bool|null, negate: bool}>|null
     */
    public static function conditions(array $entry): ?array
    {
        $conditions = [];

        foreach (['showIf' => false, 'showIfNot' => true] as $key => $negate) {
            $condition = $entry[$key] ?? null;

            if (is_string($condition) && $condition !== '') {
                $conditions[] = ['path' => self::path($condition), 'value' => null, 'negate' => $negate];
            } elseif (is_array($condition) && isset($condition['field'])) {
                $conditions[] = ['path' => self::path((string) $condition['field']), 'value' => self::expected($condition['value'] ?? null), 'negate' => $negate];
            }
        }

        return $conditions === [] ? null : $conditions;
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $values
     */
    public static function visibleOn(array $field, array $values): bool
    {
        if (array_key_exists('show', $field) && ! $field['show']) {
            return false;
        }

        if (isset($field['showIf']) && ! self::conditionHolds($field['showIf'], $values)) {
            return false;
        }

        return ! (isset($field['showIfNot']) && self::conditionHolds($field['showIfNot'], $values));
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private static function conditionHolds(mixed $condition, array $values): bool
    {
        if (is_string($condition)) {
            return self::jsTruthy(data_get($values, self::path($condition)));
        }

        if (is_array($condition) && isset($condition['field'])) {
            $actual = data_get($values, self::path((string) $condition['field']));
            $expected = self::expected($condition['value'] ?? null);

            return is_bool($expected) ? self::isFilled($actual) === $expected : self::jsString($actual) === $expected;
        }

        return true;
    }

    /**
     * A boolean stays one, so `value: true` compares whether the field is filled; anything else is text.
     */
    private static function expected(mixed $value): string|bool
    {
        return is_bool($value) ? $value : (self::jsString($value) ?? '');
    }

    /** The rule of a boolean condition, the same as `isFilled()` of `@noerd/react`. */
    private static function isFilled(mixed $value): bool
    {
        if (is_array($value)) {
            return $value !== [];
        }

        return ! in_array($value, [null, false, 0, 0.0, '', '0', 'false'], true);
    }

    private static function path(string $path): string
    {
        return (string) preg_replace('/[^A-Za-z0-9_.]/', '', $path);
    }

    /** JavaScript truthiness: '0' and an empty array are truthy there. */
    private static function jsTruthy(mixed $value): bool
    {
        return ! ($value === null || $value === false || $value === 0 || $value === 0.0 || $value === '');
    }

    /** JavaScript's `String(value ?? '')`. */
    private static function jsString(mixed $value): ?string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default => null,
        };
    }
}
