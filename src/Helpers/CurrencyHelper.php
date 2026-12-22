<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Illuminate\Support\Number;
use Noerd\Models\NoerdSettings;
use NumberFormatter;

/**
 * Money in the tenant currency, written in the reader's locale or the tenant's document locale.
 */
final class CurrencyHelper
{
    /**
     * What `noerd.currency.available` ships with.
     */
    public const CURRENCIES = [
        'EUR' => 'Euro',
        'USD' => 'US Dollar',
        'GBP' => 'British Pound',
        'CHF' => 'Swiss Franc',
        'CZK' => 'Czech Koruna',
        'DKK' => 'Danish Krone',
    ];

    public const DEFAULT_CURRENCY = 'EUR';

    /** @var array<string, array{code: string, symbol: string, decimal_separator: string, thousands_separator: string, symbol_position: string}> */
    private static array $configCache = [];

    /**
     * ISO 4217 code => English name (a translation key).
     *
     * @return array<string, string>
     */
    public static function currencies(): array
    {
        $available = array_filter(
            (array) config('noerd.currency.available', []),
            fn(mixed $name, int|string $code): bool => is_string($name) && preg_match('/^[A-Z]{3}$/', (string) $code) === 1,
            ARRAY_FILTER_USE_BOTH,
        );

        return $available === [] ? self::CURRENCIES : $available;
    }

    public static function codeForTenant(?int $tenantId = null): string
    {
        $currencies = self::currencies();
        $code = (string) NoerdSettings::forTenant($tenantId)->currency;

        if (isset($currencies[$code])) {
            return $code;
        }

        // Validated so a typo in the config cannot produce an unformattable currency.
        $configured = (string) config('noerd.currency.default', self::DEFAULT_CURRENCY);

        return isset($currencies[$configured]) ? $configured : (string) array_key_first($currencies);
    }

    public static function format(float $value, ?int $tenantId = null, ?string $locale = null): string
    {
        return self::formatIn($value, self::codeForTenant($tenantId), $locale ?? FormatHelper::locale($tenantId));
    }

    /**
     * An amount on a document, in the tenant locale regardless of the acting user.
     */
    public static function formatForDocument(float $value, ?int $tenantId = null): string
    {
        return self::formatIn($value, self::codeForTenant($tenantId), FormatHelper::tenantLocale($tenantId));
    }

    /**
     * An amount in an explicit currency, such as that of an imported bank transaction.
     */
    public static function formatIn(float $value, string $currency, ?string $locale = null): string
    {
        return (string) Number::currency($value, in: $currency, locale: $locale ?? FormatHelper::locale());
    }

    public static function symbol(?int $tenantId = null, ?string $locale = null): string
    {
        return self::configForTenant($tenantId, $locale)['symbol'];
    }

    /**
     * @return array{code: string, symbol: string, decimal_separator: string, thousands_separator: string, symbol_position: 'before'|'after'}
     */
    public static function configForTenant(?int $tenantId = null, ?string $locale = null): array
    {
        $code = self::codeForTenant($tenantId);
        $locale ??= FormatHelper::locale($tenantId);

        return self::$configCache[$code . '|' . $locale] ??= self::icuConfig($code, $locale);
    }

    /**
     * @return array<string, string>
     */
    public static function options(?string $locale = null): array
    {
        $locale ??= FormatHelper::locale();
        $options = [];

        foreach (self::currencies() as $code => $name) {
            $options[$code] = $code . ' - ' . __($name) . ' (' . self::formatIn(1234.56, $code, $locale) . ')';
        }

        return $options;
    }

    public static function clearCache(): void
    {
        self::$configCache = [];
        NoerdSettings::clearCache();
    }

    /**
     * @return array{code: string, symbol: string, decimal_separator: string, thousands_separator: string, symbol_position: 'before'|'after'}
     */
    private static function icuConfig(string $code, string $locale): array
    {
        $formatter = new NumberFormatter($locale, NumberFormatter::CURRENCY);
        $formatter->setTextAttribute(NumberFormatter::CURRENCY_CODE, $code);

        $decimalSeparator = (string) $formatter->getSymbol(NumberFormatter::MONETARY_SEPARATOR_SYMBOL);
        $thousandsSeparator = (string) $formatter->getSymbol(NumberFormatter::MONETARY_GROUPING_SEPARATOR_SYMBOL);

        // ICU decides the symbol: strip digits, separators and spaces from a formatted sample.
        $sample = (string) $formatter->formatCurrency(1234.56, $code);
        $symbol = mb_trim((string) preg_replace('/[\p{N}\p{Z}\s.,\x{2019}\x{27}]+/u', '', $sample));

        return [
            'code' => $code,
            'symbol' => $symbol !== '' ? $symbol : $code,
            'decimal_separator' => $decimalSeparator !== '' ? $decimalSeparator : '.',
            'thousands_separator' => $thousandsSeparator,
            'symbol_position' => preg_match('/^\p{N}/u', mb_trim($sample)) === 1 ? 'after' : 'before',
        ];
    }
}
