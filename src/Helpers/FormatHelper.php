<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Number;
use Noerd\Models\NoerdSettings;
use Noerd\Services\RequestStateService;
use NumberFormatter;

/**
 * Display formatting of numbers, dates and times: the user locale for the backend, the tenant locale for documents.
 */
final class FormatHelper
{
    public static function locale(?int $tenantId = null): string
    {
        $user = NoerdAuth::user();
        $cacheKey = ($user->id ?? 0) . '|' . ($tenantId ?? TenantHelper::currentTenantId() ?? 0);

        $memo = &RequestStateService::bucket('noerd.format-locale');

        return $memo[$cacheKey] ??= (function () use ($user, $tenantId): string {
            $userLocale = $user?->format_locale;

            return Locales::isSupported($userLocale)
                ? Locales::normalize($userLocale)
                : self::tenantLocale($tenantId);
        })();
    }

    /**
     * The document locale of a tenant, independent of the acting user.
     */
    public static function tenantLocale(?int $tenantId = null): string
    {
        $settingsLocale = NoerdSettings::forTenant($tenantId)->locale;
        if (Locales::isSupported($settingsLocale)) {
            return Locales::normalize($settingsLocale);
        }

        return Locales::defaultFor(app()->getLocale());
    }

    public static function clearCache(): void
    {
        RequestStateService::forget('noerd.format-locale');
    }

    /**
     * A decimal with a fixed number of fraction digits.
     */
    public static function decimal(float $value, int $decimals = 2, ?string $locale = null): string
    {
        return (string) Number::format($value, precision: $decimals, locale: $locale ?? self::locale());
    }

    /**
     * A quantity with trailing zeros dropped.
     */
    public static function number(float $value, ?int $maxDecimals = 2, ?string $locale = null): string
    {
        return (string) Number::format($value, maxPrecision: $maxDecimals, locale: $locale ?? self::locale());
    }

    public static function percent(float $value, int $decimals = 0, ?string $locale = null): string
    {
        return (string) Number::percentage($value, precision: $decimals, locale: $locale ?? self::locale());
    }

    public static function date(mixed $value, ?string $locale = null): string
    {
        $carbon = self::carbon($value);
        if ($carbon === null) {
            return '';
        }

        return $carbon->locale($locale ?? self::locale())->isoFormat('L');
    }

    public static function dateTime(mixed $value, ?string $locale = null): string
    {
        $carbon = self::carbon($value);
        if ($carbon === null) {
            return '';
        }

        return $carbon->locale($locale ?? self::locale())->isoFormat('L LT');
    }

    public static function time(mixed $value, ?string $locale = null): string
    {
        $carbon = self::carbon($value);
        if ($carbon === null) {
            return '';
        }

        return $carbon->locale($locale ?? self::locale())->isoFormat('LT');
    }

    /**
     * A date written out with its month name.
     */
    public static function longDate(mixed $value, ?string $locale = null): string
    {
        $carbon = self::carbon($value);

        return $carbon === null ? '' : $carbon->locale($locale ?? self::locale())->isoFormat('LL');
    }

    /**
     * The weekday name: `long`, `short` or `min`.
     */
    public static function weekday(mixed $value, string $width = 'long', ?string $locale = null): string
    {
        $carbon = self::carbon($value);
        if ($carbon === null) {
            return '';
        }

        $format = match ($width) {
            'short' => 'ddd',
            'min' => 'dd',
            default => 'dddd',
        };

        return $carbon->locale($locale ?? self::locale())->isoFormat($format);
    }

    public static function monthName(mixed $value, bool $withYear = false, ?string $locale = null): string
    {
        $carbon = self::carbon($value);
        if ($carbon === null) {
            return '';
        }

        return $carbon->locale($locale ?? self::locale())->isoFormat($withYear ? 'MMMM YYYY' : 'MMMM');
    }

    /**
     * A file size with its unit, trailing zeros dropped.
     */
    public static function fileSize(int|float $bytes, ?int $maxDecimals = 2, ?string $locale = null): string
    {
        return (string) Number::withLocale(
            $locale ?? self::locale(),
            static fn(): string => (string) Number::fileSize($bytes, maxPrecision: $maxDecimals),
        );
    }

    /**
     * A date on a document, in the tenant locale.
     */
    public static function documentDate(mixed $value, ?int $tenantId = null): string
    {
        return self::date($value, self::tenantLocale($tenantId));
    }

    public static function documentDateTime(mixed $value, ?int $tenantId = null): string
    {
        return self::dateTime($value, self::tenantLocale($tenantId));
    }

    public static function documentDecimal(float $value, int $decimals = 2, ?int $tenantId = null): string
    {
        return self::decimal($value, $decimals, self::tenantLocale($tenantId));
    }

    public static function csvDelimiter(): string
    {
        return (string) config('noerd.format.csv_delimiter', ';');
    }

    /**
     * @return array{decimal: string, group: string}
     */
    public static function numberSymbols(string $locale): array
    {
        $formatter = new NumberFormatter($locale, NumberFormatter::DECIMAL);

        return [
            'decimal' => (string) $formatter->getSymbol(NumberFormatter::DECIMAL_SEPARATOR_SYMBOL),
            'group' => (string) $formatter->getSymbol(NumberFormatter::GROUPING_SEPARATOR_SYMBOL),
        ];
    }

    private static function carbon(mixed $value): ?Carbon
    {
        if (! $value) {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value);
        }

        return Carbon::parse($value);
    }
}
