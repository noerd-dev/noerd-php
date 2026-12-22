<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Illuminate\Support\Str;
use Noerd\Models\NoerdLanguage;
use Noerd\Services\SetupCollectionService;

/**
 * @internal
 */
final class SetupFieldTypeConverter
{
    /**
     * Convert entry data after the field types of a collection changed.
     *
     * @param  array<string, mixed>  $currentData
     * @return array<string, mixed>
     */
    public static function convertCollectionData(array $currentData, string $collectionKey): array
    {
        $collectionFields = SetupCollectionService::getCollectionFields($collectionKey);

        if (! $collectionFields || ! isset($collectionFields['fields'])) {
            return $currentData;
        }

        $convertedData = $currentData;
        $languageCodes = self::languageCodes();

        foreach ($collectionFields['fields'] as $field) {
            $fieldName = (string) ($field['field'] ?? '');
            $fieldType = $field['type'] ?? 'text';

            if (! array_key_exists($fieldName, $currentData)) {
                continue;
            }

            $currentValue = $currentData[$fieldName];

            if (in_array($fieldType, ['translatableText', 'translatableRichText', 'translatableTextarea'], true)) {
                $convertedData[$fieldName] = self::convertToTranslatableField($currentValue, $languageCodes);
            } else {
                $convertedData[$fieldName] = self::convertFromTranslatableField($currentValue, $languageCodes);
            }
        }

        return $convertedData;
    }

    /**
     * A structured value cannot be stringified, so it starts with empty slots.
     *
     * @param  list<string>|null  $languageCodes
     * @return array<string, mixed>
     */
    private static function convertToTranslatableField(mixed $value, ?array $languageCodes = null): array
    {
        if (is_array($value) && self::isLanguageMap($value, $languageCodes ?? self::languageCodes())) {
            return $value;
        }

        $codes = NoerdLanguage::activeCodes() ?: ['en'];
        $stringValue = is_scalar($value) ? (string) $value : '';

        return array_fill_keys($codes, $stringValue);
    }

    /**
     * Only a language map collapses; anything else stays, so a type switch never wipes data.
     *
     * @param  list<string>|null  $languageCodes
     */
    private static function convertFromTranslatableField(mixed $value, ?array $languageCodes = null): mixed
    {
        if (! is_array($value) || ! self::isLanguageMap($value, $languageCodes ?? self::languageCodes())) {
            return $value;
        }

        $default = $value[NoerdLanguage::defaultCode()] ?? null;
        if ($default !== null && $default !== '') {
            return $default;
        }

        foreach ($value as $translation) {
            if ($translation !== null && $translation !== '') {
                return $translation;
            }
        }

        return '';
    }

    /**
     * A plain map like `['min' => 1]` is no translation although its keys look like language codes.
     *
     * @param  array<int|string, mixed>  $value
     * @param  list<string>  $languageCodes
     */
    private static function isLanguageMap(array $value, array $languageCodes): bool
    {
        if ($value === []) {
            return false;
        }

        $known = array_flip($languageCodes);

        foreach ($value as $key => $translation) {
            if (! is_string($key) || ! isset($known[mb_strtolower($key)])) {
                return false;
            }

            if ($translation !== null && ! is_scalar($translation)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The lowercased codes a translatable value may be keyed by; languages deactivated or not added yet keep theirs.
     *
     * @return list<string>
     */
    private static function languageCodes(): array
    {
        $codes = TenantHelper::currentTenantId() !== null
            ? [...NoerdLanguage::query()->pluck('code')->all(), ...array_keys(AdminLanguages::available())]
            : [];

        if ($codes === []) {
            $codes = ['en'];

            foreach (Locales::SUPPORTED as $locale) {
                $codes[] = $locale;
                $codes[] = Str::before($locale, '-');
            }
        }

        return array_values(array_unique(array_map(
            fn(mixed $code): string => mb_strtolower((string) $code),
            $codes,
        )));
    }
}
