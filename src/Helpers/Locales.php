<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Illuminate\Support\Carbon;
use Illuminate\Support\Number;
use Locale;

/**
 * The fixed locales noerd formats numbers, dates and currencies in; a locale is not a language.
 */
final class Locales
{
    public const SUPPORTED = [
        'de-DE',
        'de-AT',
        'de-CH',
        'en-US',
        'en-GB',
        'en-IE',
        'fr-FR',
        'fr-CH',
        'it-IT',
        'it-CH',
        'nl-NL',
        'nl-BE',
        'es-ES',
        'pt-PT',
        'pl-PL',
        'cs-CZ',
        'da-DK',
        'sv-SE',
        'nb-NO',
        'fi-FI',
        'ro-RO',
        'bg-BG',
    ];

    public const DEFAULT = 'en-US';

    private const LANGUAGE_DEFAULTS = [
        'de' => 'de-DE',
        'en' => 'en-US',
        'fr' => 'fr-FR',
        'it' => 'it-IT',
        'nl' => 'nl-NL',
        'es' => 'es-ES',
        'pt' => 'pt-PT',
        'pl' => 'pl-PL',
        'cs' => 'cs-CZ',
        'da' => 'da-DK',
        'sv' => 'sv-SE',
        'nb' => 'nb-NO',
        'no' => 'nb-NO',
        'fi' => 'fi-FI',
        'ro' => 'ro-RO',
        'bg' => 'bg-BG',
    ];

    public static function isSupported(?string $locale): bool
    {
        return $locale !== null && in_array(self::normalize($locale), self::SUPPORTED, true);
    }

    /**
     * `de_de` / `de-de` → `de-DE`; anything without a region stays as given.
     */
    public static function normalize(string $locale): string
    {
        $parts = preg_split('/[-_]/', mb_trim($locale), 2) ?: [];
        $language = mb_strtolower($parts[0] ?? '');

        if (! isset($parts[1]) || $parts[1] === '') {
            return $language;
        }

        return $language . '-' . mb_strtoupper($parts[1]);
    }

    /**
     * The supported locale for a language code (`de` → `de-DE`), else the default.
     */
    public static function defaultFor(?string $language): string
    {
        if ($language === null || mb_trim($language) === '') {
            return self::DEFAULT;
        }

        $normalized = self::normalize($language);

        if (in_array($normalized, self::SUPPORTED, true)) {
            return $normalized;
        }

        $languageOnly = explode('-', $normalized, 2)[0];

        return self::LANGUAGE_DEFAULTS[$languageOnly] ?? self::DEFAULT;
    }

    /**
     * @return array<string, string>
     */
    public static function options(?string $displayLanguage = null): array
    {
        $options = [];
        foreach (self::SUPPORTED as $locale) {
            $options[$locale] = self::label($locale, $displayLanguage);
        }

        return $options;
    }

    private static function label(string $locale, ?string $displayLanguage = null): string
    {
        $displayName = Locale::getDisplayName($locale, $displayLanguage ?? app()->getLocale()) ?: $locale;

        return $displayName . ' · ' . self::sample($locale);
    }

    private static function sample(string $locale): string
    {
        $number = (string) Number::format(1234.56, precision: 2, locale: $locale);
        $date = Carbon::create(2026, 12, 31)->locale($locale)->isoFormat('L');

        return $number . ' · ' . $date;
    }
}
