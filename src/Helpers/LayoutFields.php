<?php

declare(strict_types=1);

namespace Noerd\Helpers;

/**
 * Walks a YAML field layout through nested `type: block` groups.
 */
final class LayoutFields
{
    /**
     * Visit every non-block field; the visitor returns false to stop.
     *
     * @param  array<int, array<string, mixed>>  $fields
     * @param  callable(array<string, mixed>): (bool|null|void)  $visitor
     */
    public static function walk(array $fields, callable $visitor): bool
    {
        foreach ($fields as $field) {
            if (! is_array($field)) {
                continue;
            }

            if (($field['type'] ?? null) === 'block') {
                if (! self::walk($field['fields'] ?? [], $visitor)) {
                    return false;
                }

                continue;
            }

            if ($visitor($field) === false) {
                return false;
            }
        }

        return true;
    }

    /**
     * Rewrite every non-block field.
     *
     * @param  array<int, array<string, mixed>>  $fields
     * @param  callable(array<string, mixed>): array<string, mixed>  $mapper
     * @return array<int, array<string, mixed>>
     */
    public static function map(array $fields, callable $mapper): array
    {
        foreach ($fields as $index => $field) {
            if (! is_array($field)) {
                continue;
            }

            if (($field['type'] ?? null) === 'block') {
                $fields[$index]['fields'] = self::map($field['fields'] ?? [], $mapper);

                continue;
            }

            $fields[$index] = $mapper($field);
        }

        return $fields;
    }

    /**
     * Keep the non-block fields the callback accepts; a block that loses its last field goes with them.
     *
     * @param  array<int, mixed>  $fields
     * @param  callable(array<string, mixed>): bool  $keeps
     * @return list<mixed>
     */
    public static function filter(array $fields, callable $keeps): array
    {
        $kept = [];

        foreach ($fields as $field) {
            if (! is_array($field)) {
                $kept[] = $field;

                continue;
            }

            if (($field['type'] ?? null) === 'block') {
                $children = is_array($field['fields'] ?? null) ? $field['fields'] : [];
                $field['fields'] = self::filter($children, $keeps);

                if ($field['fields'] !== [] || $children === []) {
                    $kept[] = $field;
                }

                continue;
            }

            if ($keeps($field)) {
                $kept[] = $field;
            }
        }

        return $kept;
    }

    /**
     * Drop every field whose name is not safe; a crafted name in a stored layout must not become script.
     *
     * @param  array<int, mixed>  $fields
     * @param  (callable(string): void)|null  $onDropped
     * @return array<int, mixed>
     */
    public static function withoutUnsafeNames(array $fields, ?callable $onDropped = null): array
    {
        $kept = [];

        foreach ($fields as $field) {
            if (! is_array($field)) {
                $kept[] = $field;

                continue;
            }

            if (($field['type'] ?? null) === 'block') {
                $field['fields'] = self::withoutUnsafeNames(is_array($field['fields'] ?? null) ? $field['fields'] : [], $onDropped);
                $kept[] = $field;

                continue;
            }

            if (array_key_exists('field', $field) && ! self::isSafeName($field['field'])) {
                if ($onDropped !== null) {
                    $onDropped(is_scalar($field['field']) ? (string) $field['field'] : get_debug_type($field['field']));
                }

                continue;
            }

            $kept[] = $field;
        }

        return $kept;
    }

    /**
     * Whether a field name holds nothing that could end a string or form an expression in the frontend.
     */
    private static function isSafeName(mixed $name): bool
    {
        return is_string($name) && $name !== '' && preg_match('/^[\p{L}\p{N}_. \/-]+$/u', $name) === 1;
    }
}
