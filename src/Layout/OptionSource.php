<?php

declare(strict_types=1);

namespace Noerd\Layout;

use Noerd\Services\PicklistRegistryService;
use Noerd\Services\SetupCollectionService;

/**
 * Where the `options:` of a field, filter or column come from: rows, a picklist or a setup collection.
 */
final class OptionSource
{
    public const KEYS = ['picklist', 'collection', 'label', 'value'];

    /**
     * @param  array<string, mixed>  $entry
     */
    public static function picklist(array $entry): ?string
    {
        return self::named($entry, 'picklist');
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array{key: string, label: string, value: string|null}|null
     */
    public static function collection(array $entry): ?array
    {
        $key = self::named($entry, 'collection');

        return $key === null ? null : [
            'key' => $key,
            'label' => self::named($entry, 'label') ?? 'name',
            'value' => self::named($entry, 'value'),
        ];
    }

    /**
     * The rows written in the YAML, or null for a source or no options at all; the text of a plain list is value and label.
     *
     * @param  array<string, mixed>  $entry
     * @return array<int|string, mixed>|null
     */
    public static function rows(array $entry): ?array
    {
        $options = $entry['options'] ?? null;

        if (! is_array($options) || self::isSource($options)) {
            return null;
        }

        return array_is_list($options)
            ? array_map(fn(mixed $option): mixed => is_scalar($option) ? ['value' => $option, 'label' => (string) $option] : $option, $options)
            : $options;
    }

    /**
     * The choices of any source: the rows of the YAML, a picklist or a collection as `value` and `label`.
     *
     * @param  array<string, mixed>  $entry
     * @return array<int|string, mixed>
     */
    public static function resolve(array $entry): array
    {
        $picklist = self::picklist($entry);

        if ($picklist !== null) {
            $provider = app(PicklistRegistryService::class)->get($picklist);

            return $provider === null ? [] : PicklistRegistryService::normalize($provider());
        }

        $collection = self::collection($entry);

        return $collection === null
            ? self::rows($entry) ?? []
            : SetupCollectionService::selectOptions($collection['key'], $collection['label'], $collection['value']);
    }

    /**
     * @param  array<int|string, mixed>  $options
     */
    private static function isSource(array $options): bool
    {
        return array_key_exists('picklist', $options) || array_key_exists('collection', $options);
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private static function named(array $entry, string $key): ?string
    {
        $options = $entry['options'] ?? null;
        $name = is_array($options) && self::isSource($options) ? ($options[$key] ?? null) : null;

        return is_string($name) && $name !== '' ? $name : null;
    }
}
