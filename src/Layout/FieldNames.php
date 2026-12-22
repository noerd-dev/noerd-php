<?php

declare(strict_types=1);

namespace Noerd\Layout;

/**
 * The value of the record a layout field binds.
 */
final class FieldNames
{
    private const UNBOUND_TYPES = ['spacer', 'block'];

    /**
     * The path under the record, or null for an entry that holds no value.
     *
     * @param  array<string, mixed>  $field
     */
    public static function of(array $field): ?string
    {
        $name = $field['field'] ?? null;

        return is_string($name) && $name !== '' && ! in_array($field['type'] ?? null, self::UNBOUND_TYPES, true) ? $name : null;
    }
}
