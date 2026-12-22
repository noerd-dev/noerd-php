<?php

declare(strict_types=1);

namespace Noerd\Layout;

use BackedEnum;
use Noerd\Helpers\CurrencyHelper;
use Noerd\Helpers\DisplayValue;
use Noerd\Helpers\FormatHelper;
use Noerd\Services\RelationTitleResolverService;
use Stringable;
use UnitEnum;

/**
 * Turns a list cell value into display text, the same way for every rendering mode.
 *
 * @internal
 */
final class ListCellFormatter
{
    public const COLORS = ['green', 'yellow', 'orange', 'red', 'blue', 'purple', 'gray'];

    public static function scalar(mixed $value): mixed
    {
        return $value instanceof BackedEnum ? $value->value : ($value instanceof UnitEnum ? $value->name : $value);
    }

    /**
     * Resolve a picklist value to its untranslated option label.
     *
     * @param  array<int|string, array{value?: mixed, label?: string}|string>  $options
     */
    public static function badgeLabel(mixed $value, array $options): string
    {
        $value = self::scalar($value);

        foreach ($options as $key => $option) {
            $optionValue = is_array($option) ? ($option['value'] ?? null) : $key;
            $optionLabel = is_array($option) ? ($option['label'] ?? $optionValue) : $option;

            if ($optionValue !== null && (string) $optionValue === self::text($value)) {
                return self::text($optionLabel ?? $value);
            }
        }

        return self::text($value);
    }

    /**
     * The known color of the option a badge shows, else null.
     *
     * @param  array<int|string, array{value?: mixed, label?: string, color?: string}|string>  $options
     */
    public static function badgeColor(mixed $value, array $options): ?string
    {
        $value = self::text($value);

        foreach ($options as $option) {
            if (is_array($option) && isset($option['value']) && (string) $option['value'] === $value) {
                return self::color($option['color'] ?? null);
            }
        }

        return null;
    }

    /**
     * Display text of a value for a column type.
     *
     * @param  array<string, mixed>  $column
     */
    public static function format(mixed $value, array $column): string
    {
        if (($column['translatable'] ?? false) === true && is_array($value)) {
            $value = DisplayValue::normalize(array_filter($value, static fn(mixed $text): bool => $text !== null && $text !== ''));

            return ($column['type'] ?? null) === 'richText' ? self::plain($value) : $value;
        }

        $value = self::scalar($value);

        return match ($column['type'] ?? 'text') {
            'currency' => is_numeric($value) ? CurrencyHelper::format((float) $value) : self::text($value),
            'date' => FormatHelper::date($value),
            'datetime' => FormatHelper::dateTime($value),
            'time' => FormatHelper::time($value),
            'number' => is_numeric($value) ? FormatHelper::number((float) $value, 2) : self::text($value),
            'bool' => self::truthy($value) ? __('Yes') : __('No'),
            'boolCheck' => self::truthy($value) ? __('Yes') : '',
            'badge' => __(self::badgeLabel($value, $column['options'] ?? [])),
            'relationBadge' => self::relationTitle((string) ($column['field'] ?? ''), $value),
            'customAttribute' => DisplayValue::normalize($value),
            'badgeWithText' => self::line(array_values(array_diff_key(self::badgeWithText($value), ['variant' => true]))),
            'coloredText' => self::line([mb_trim(self::coloredText($value)['prefix']), self::coloredText($value)['text']]),
            'richText' => self::plain(self::text($value)),
            'preview' => (string) (self::preview($value)['url'] ?? ''),
            default => self::text($value),
        };
    }

    /**
     * The plain text of an untyped value; an array joins its scalar items.
     */
    public static function text(mixed $value): string
    {
        $value = self::scalar($value);

        if ($value === null) {
            return '';
        }

        if (is_array($value)) {
            $items = array_filter($value, static fn(mixed $item): bool => is_scalar($item) && $item !== '' && $item !== false);

            return implode(', ', array_map(static fn(mixed $item): string => (string) $item, $items));
        }

        if (is_object($value)) {
            return $value instanceof Stringable || method_exists($value, '__toString') ? (string) $value : '';
        }

        return (string) $value;
    }

    /**
     * Normalised shape of a `coloredText` value.
     *
     * @return array{text: string, color: ?string, prefix: string, icon: ?string}
     */
    public static function coloredText(mixed $value): array
    {
        $value = self::scalar($value);
        $value = is_array($value) ? $value : ['text' => $value];

        return [
            'text' => self::text($value['text'] ?? null),
            'color' => self::color($value['color'] ?? null),
            'prefix' => self::text($value['prefix'] ?? null),
            'icon' => is_string($value['icon'] ?? null) && $value['icon'] !== '' ? $value['icon'] : null,
        ];
    }

    /**
     * Normalised shape of a `badgeWithText` value.
     *
     * @return array{badge: string, variant: string, text: string}
     */
    public static function badgeWithText(mixed $value): array
    {
        $value = self::scalar($value);

        if (! is_array($value)) {
            return ['badge' => '', 'variant' => 'primary', 'text' => self::text($value)];
        }

        return [
            'badge' => self::text($value['badge'] ?? null),
            'variant' => (string) ($value['variant'] ?? 'primary'),
            'text' => self::text($value['text'] ?? null),
        ];
    }

    /**
     * The picture of a `preview` cell, or null when there is nothing to show.
     *
     * @return array{url: ?string, icon: ?string, color: string, label: string}|null
     */
    public static function preview(mixed $value): ?array
    {
        if (is_string($value)) {
            $value = ['url' => $value];
        }

        if (! is_array($value)) {
            return null;
        }

        $url = is_string($value['url'] ?? null) && $value['url'] !== '' ? $value['url'] : null;
        $icon = is_string($value['icon'] ?? null) && $value['icon'] !== '' ? $value['icon'] : null;

        if ($url === null && $icon === null) {
            return null;
        }

        return [
            'url' => $url,
            'icon' => $icon,
            'color' => self::color($value['color'] ?? null) ?? 'gray',
            'label' => (string) ($value['label'] ?? ''),
        ];
    }

    /**
     * A model without a boolean cast hands over `1` or `"0"`.
     */
    public static function truthy(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    private static function color(mixed $color): ?string
    {
        return in_array($color, self::COLORS, true) ? $color : null;
    }

    /**
     * The title of a foreign-key value.
     */
    private static function relationTitle(string $field, mixed $value): string
    {
        $value = self::scalar($value);

        if ($value === null || $value === '' || is_array($value) || $field === '') {
            return '';
        }

        return (string) (app(RelationTitleResolverService::class)->title($field, $value) ?? '');
    }

    /**
     * The start of a rich text without its markup.
     */
    private static function plain(string $html): string
    {
        return mb_strimwidth(mb_trim(html_entity_decode(strip_tags($html))), 0, 120, '…');
    }

    /**
     * @param  array<int, string>  $parts
     */
    private static function line(array $parts): string
    {
        return implode(' ', array_filter($parts, static fn(string $part): bool => $part !== ''));
    }
}
