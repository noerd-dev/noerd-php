<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Noerd\Helpers\FormatHelper;
use Noerd\Models\NoerdSettings;
use Noerd\Tests\Support\CreatesReaders;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, CreatesReaders::class);

describe('locale', function (): void {
    it('is the one of the person, for documents the one of the tenant', function (): void {
        $this->actingAsReader('en-GB', ['locale' => 'de-DE']);

        expect(FormatHelper::locale())->toBe('en-GB')
            ->and(FormatHelper::tenantLocale())->toBe('de-DE');
    });

    it('is the one of the tenant for a person without one', function (): void {
        $this->actingAsReader(null, ['locale' => 'fr-FR']);

        expect(FormatHelper::locale())->toBe('fr-FR');
    });

    it('follows the language of the application where nobody chose one', function (string $language, string $locale): void {
        $this->actingAsReader();
        app()->setLocale($language);

        expect(FormatHelper::locale())->toBe($locale)
            ->and(FormatHelper::tenantLocale())->toBe($locale);
    })->with([
        'a known language' => ['de', 'de-DE'],
        'an unknown language' => ['xx', 'en-US'],
    ]);

    it('ignores an unsupported one of the person and of the tenant', function (): void {
        $this->actingAsReader('klingon', ['locale' => 'xx-XX']);

        expect(FormatHelper::locale())->toBe('en-US');
    });

    it('is understood with an underscore and in lower case', function (): void {
        $this->actingAsReader('de_de');

        expect(FormatHelper::locale())->toBe('de-DE');
    });

    it('follows a setting saved in the same request', function (): void {
        $reader = $this->actingAsReader();
        expect(FormatHelper::locale())->toBe('en-US');

        NoerdSettings::updateForTenant(['locale' => 'da-DK'], (int) $reader->selected_tenant_id);
        expect(FormatHelper::locale())->toBe('da-DK');

        $reader->setting->update(['format_locale' => 'fr-FR']);
        expect(FormatHelper::locale())->toBe('fr-FR')
            ->and(FormatHelper::tenantLocale())->toBe('da-DK');
    });
});

describe('dates and numbers', function (): void {
    beforeEach(function (): void {
        $this->moment = Carbon::create(2026, 9, 3, 14, 5);
    });

    it('writes them in the locale of the reader', function (): void {
        $this->actingAsReader('de-DE', ['locale' => 'en-US']);

        expect(FormatHelper::date($this->moment))->toBe('03.09.2026')
            ->and(FormatHelper::dateTime($this->moment))->toBe('03.09.2026 14:05')
            ->and(FormatHelper::time($this->moment))->toBe('14:05')
            ->and(FormatHelper::longDate($this->moment))->toBe('3. September 2026')
            ->and(FormatHelper::weekday($this->moment))->toBe('Donnerstag')
            ->and(FormatHelper::monthName('2026-03-01'))->toBe('März')
            ->and(FormatHelper::decimal(1234.5))->toBe('1.234,50')
            ->and(FormatHelper::number(2.5))->toBe('2,5')
            ->and(zzNormalizeSpaces(FormatHelper::percent(19)))->toBe('19 %')
            ->and(FormatHelper::fileSize(1572864))->toBe('1,5 MB');
    });

    it('writes them in a locale the caller names', function (): void {
        expect(FormatHelper::date('2026-09-03', 'en-US'))->toBe('09/03/2026')
            ->and(FormatHelper::dateTime($this->moment, 'en-US'))->toBe('09/03/2026 2:05 PM')
            ->and(FormatHelper::time($this->moment, 'en-US'))->toBe('2:05 PM')
            ->and(FormatHelper::longDate($this->moment, 'en-US'))->toBe('September 3, 2026')
            ->and(FormatHelper::weekday($this->moment, locale: 'en-US'))->toBe('Thursday')
            ->and(FormatHelper::decimal(1234.5, locale: 'en-US'))->toBe('1,234.50')
            ->and(FormatHelper::number(2.5, locale: 'en-US'))->toBe('2.5')
            ->and(FormatHelper::percent(19, locale: 'en-US'))->toBe('19%')
            ->and(FormatHelper::fileSize(1572864, locale: 'en-US'))->toBe('1.5 MB');
    });

    it('writes them in the locale of the tenant on a document', function (): void {
        $tenantId = (int) $this->actingAsReader('en-US', ['locale' => 'de-DE'])->selected_tenant_id;

        expect(FormatHelper::documentDate('2026-09-03', $tenantId))->toBe('03.09.2026')
            ->and(FormatHelper::documentDateTime('2026-09-03 14:05', $tenantId))->toBe('03.09.2026 14:05')
            ->and(FormatHelper::documentDecimal(1234.5, 2, $tenantId))->toBe('1.234,50');
    });

    it('writes nothing without a date', function (string $method): void {
        expect(FormatHelper::{$method}(null))->toBe('')
            ->and(FormatHelper::{$method}(''))->toBe('');
    })->with(['date', 'dateTime', 'time', 'longDate', 'weekday', 'monthName']);

    it('writes a shorter weekday and a month with its year', function (): void {
        expect(FormatHelper::weekday($this->moment, 'short', 'en-US'))->toBe('Thu')
            ->and(FormatHelper::weekday($this->moment, 'min', 'en-US'))->toBe('Th')
            ->and(FormatHelper::monthName($this->moment, withYear: true, locale: 'en-US'))->toBe('September 2026');
    });

    it('drops the trailing zeros of a quantity and of a file size', function (): void {
        expect(FormatHelper::number(2.0, 3, 'en-US'))->toBe('2')
            ->and(FormatHelper::fileSize(2048, locale: 'en-US'))->toBe('2 KB')
            ->and(FormatHelper::fileSize(500, locale: 'en-US'))->toBe('500 B');
    });
});
