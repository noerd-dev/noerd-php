<?php

declare(strict_types=1);

namespace Noerd\Layout;

use Carbon\Carbon;
use Illuminate\Support\Str;
use Noerd\Helpers\LayoutFields;

/**
 * The start values a field layout declares; a select without a value would show a phantom first option.
 *
 * @internal
 */
final class LayoutDefaults
{
    /**
     * @param  array<int, array<string, mixed>>  $fields
     * @return array<string, mixed>
     */
    public static function resolve(array $fields): array
    {
        $defaults = [];

        LayoutFields::walk($fields, function (array $field) use (&$defaults): void {
            $name = FieldNames::of($field);
            if (! is_string($name) || in_array($field['type'] ?? null, ['spacer', 'block'], true)) {
                return;
            }

            $key = $name;
            if ($key === '') {
                return;
            }

            if (array_key_exists('default', $field)) {
                $defaults[$key] = self::resolveToken($field['default']);

                return;
            }

            $implicit = self::firstSelectOption($field);
            if ($implicit !== null) {
                $defaults[$key] = $implicit;
            }
        });

        return $defaults;
    }

    /**
     * Resolve `today`, `now` or an offset like `+14 days`; any other value is returned as written.
     */
    public static function resolveToken(mixed $default): mixed
    {
        if (! is_string($default)) {
            return $default;
        }

        $token = mb_trim($default);

        if ($token === 'today') {
            return Carbon::today()->toDateString();
        }

        if ($token === 'now') {
            return Carbon::now()->format('Y-m-d H:i:s');
        }

        if (preg_match('/^([+-])\s*(\d+)\s*(day|days|week|weeks|month|months|year|years)$/i', $token, $matches) !== 1) {
            return $default;
        }

        $amount = (int) $matches[2] * ($matches[1] === '-' ? -1 : 1);
        $unit = Str::plural(mb_strtolower($matches[3]));

        return Carbon::today()->add($unit, $amount)->toDateString();
    }

    /**
     * The first inline option; not for a `placeholder:` or a picklist.
     *
     * @param  array<string, mixed>  $field
     */
    private static function firstSelectOption(array $field): string|int|float|null
    {
        if (($field['type'] ?? null) !== 'select') {
            return null;
        }

        $options = OptionSource::rows($field);

        if (! empty($field['placeholder']) || $options === null || $options === []) {
            return null;
        }

        $first = reset($options);

        $value = is_array($first) ? ($first['value'] ?? null) : $first;

        return is_string($value) || is_int($value) || is_float($value) ? $value : null;
    }
}
