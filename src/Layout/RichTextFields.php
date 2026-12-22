<?php

declare(strict_types=1);

namespace Noerd\Layout;

use Illuminate\Support\Arr;
use Noerd\Helpers\HtmlSanitizer;

/**
 * REST and MCP clients write rich text without the editor, so it is sanitized on every channel.
 *
 * @internal
 */
final class RichTextFields
{
    /**
     * @param  array<string, array<string, mixed>>  $fields  the fields of the form by name
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function sanitized(array $fields, array $data): array
    {
        foreach ($fields as $name => $field) {
            if (Arr::has($data, $name)) {
                Arr::set($data, $name, self::value($field, Arr::get($data, $name)));
            }
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $field
     */
    public static function value(array $field, mixed $value): mixed
    {
        if (! in_array($field['type'] ?? null, ['richText', 'translatableRichText'], true)) {
            return $value;
        }

        return is_array($value)
            ? array_map(fn(mixed $text): mixed => is_string($text) ? HtmlSanitizer::sanitize($text) : $text, $value)
            : (is_string($value) ? HtmlSanitizer::sanitize($value) : $value);
    }
}
