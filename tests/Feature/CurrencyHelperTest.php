<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Noerd\Helpers\CurrencyHelper;
use Noerd\Models\NoerdSettings;
use Noerd\Settings\SystemSettingsDefinition;
use Noerd\Tests\Support\CreatesReaders;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, CreatesReaders::class);

describe('currency of a tenant', function (): void {
    it('is the stored one while the installation offers it, else the default', function (array $tenantSettings, string $expected): void {
        config()->set('noerd.currency.default', 'GBP');
        $tenantId = (int) $this->actingAsReader(null, $tenantSettings)->selected_tenant_id;

        expect(CurrencyHelper::codeForTenant($tenantId))->toBe($expected);
    })->with([
        'an offered one' => [['currency' => 'CHF'], 'CHF'],
        'one that is not offered' => [['currency' => 'XXX'], 'GBP'],
        'none' => [[], 'GBP'],
    ]);

    it('is read once per tenant and request', function (): void {
        $tenantId = (int) $this->actingAsReader(null, ['currency' => 'USD'])->selected_tenant_id;

        DB::enableQueryLog();
        CurrencyHelper::codeForTenant($tenantId);
        CurrencyHelper::codeForTenant($tenantId);
        CurrencyHelper::format(1.0, $tenantId);

        expect(array_filter(DB::getQueryLog(), fn(array $query): bool => str_contains($query['query'], 'noerd_settings')))->toHaveCount(1);
    });

    it('follows a setting saved in the same request', function (): void {
        $tenantId = (int) $this->actingAsReader()->selected_tenant_id;
        expect(CurrencyHelper::codeForTenant($tenantId))->toBe('EUR');

        NoerdSettings::updateForTenant(['currency' => 'CHF'], $tenantId);

        expect(CurrencyHelper::codeForTenant($tenantId))->toBe('CHF');
    });
});

describe('amounts', function (): void {
    it('writes them in the locale of the reader, on documents in the one of the tenant', function (): void {
        $this->actingAsReader('de-DE', ['currency' => 'USD', 'locale' => 'en-US']);

        expect(zzNormalizeSpaces(CurrencyHelper::format(1234.56)))->toBe('1.234,56 $')
            ->and(CurrencyHelper::formatForDocument(1234.56))->toBe('$1,234.56');
    });

    it('takes a currency and a locale the caller names', function (): void {
        $this->actingAsReader('de-DE', ['currency' => 'USD']);

        expect(CurrencyHelper::format(1234.56, locale: 'en-US'))->toBe('$1,234.56')
            ->and(zzNormalizeSpaces(CurrencyHelper::formatIn(99.9, 'GBP')))->toBe('99,90 £');
    });

    it('describes the notation the reader types them in', function (string $locale, string $currency, array $expected): void {
        $this->actingAsReader($locale, ['currency' => $currency]);

        expect(CurrencyHelper::configForTenant())->toBe(['code' => $currency, ...$expected])
            ->and(CurrencyHelper::symbol())->toBe($expected['symbol']);
    })->with([
        'German' => ['de-DE', 'EUR', ['symbol' => '€', 'decimal_separator' => ',', 'thousands_separator' => '.', 'symbol_position' => 'after']],
        'American' => ['en-US', 'USD', ['symbol' => '$', 'decimal_separator' => '.', 'thousands_separator' => ',', 'symbol_position' => 'before']],
    ]);
});

describe('currencies of the installation', function (): void {
    it('offers the ones of the config', function (): void {
        $this->actingAsReader('en-US', ['currency' => 'PLN']);
        config()->set('noerd.currency.available', ['PLN' => 'Polish Zloty', 'EUR' => 'Euro']);
        $offered = fn(string $code): bool => validator(['currency' => $code], ['currency' => app(SystemSettingsDefinition::class)->rules()['currency']])->passes();

        expect(CurrencyHelper::codeForTenant())->toBe('PLN')
            ->and(array_map(zzNormalizeSpaces(...), CurrencyHelper::options()))->toBe(['PLN' => 'PLN - Polish Zloty (PLN 1,234.56)', 'EUR' => 'EUR - Euro (€1,234.56)'])
            ->and(CurrencyHelper::symbol(locale: 'pl-PL'))->toBe('zł')
            ->and($offered('PLN'))->toBeTrue()
            ->and($offered('USD'))->toBeFalse();
    });

    it('falls back to the first one while the default is none of them', function (): void {
        config()->set('noerd.currency', ['default' => 'EUR', 'available' => ['SEK' => 'Swedish Krona', 'NOK' => 'Norwegian Krone']]);

        expect(CurrencyHelper::codeForTenant())->toBe('SEK');
    });

    it('leaves out what is no currency code', function (): void {
        config()->set('noerd.currency.available', ['pln' => 'Polish Zloty', 'Euro' => 'Euro', 0 => 'USD', 'SEK' => 'Swedish Krona', 'NOK' => null]);

        expect(CurrencyHelper::currencies())->toBe(['SEK' => 'Swedish Krona']);
    });

    it('offers the shipped ones while the config names none', function (): void {
        config()->set('noerd.currency', ['default' => 'EUR']);

        expect(CurrencyHelper::currencies())->toBe((require dirname(__DIR__, 2) . '/config/noerd.php')['currency']['available']);
    });
});
