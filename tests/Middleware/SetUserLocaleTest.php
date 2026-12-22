<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Noerd\Helpers\FormatHelper;
use Noerd\Models\NoerdLanguage;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->user = actingAsNoerdUserForApp('ZZLOCALE');
    addTenantLanguage((int) $this->user->selected_tenant_id);
    Route::middleware('noerd')->get('/zz-locale', fn(): string => app()->getLocale());
    Route::middleware('web')->get('/zz-host-locale', fn(): string => app()->getLocale());
});

it('leaves a route of the host alone', function (): void {
    $this->user->locale = 'de';

    $this->get('/zz-host-locale')->assertContent(config('app.locale'));
});

it('runs in the language of the person', function (): void {
    $this->user->locale = 'de';

    $this->get('/zz-locale')->assertContent('de');
});

it('keeps the formatting locale of the person apart from their language', function (): void {
    $this->user->setting->update(['locale' => 'de', 'format_locale' => 'en-US']);
    Route::middleware('noerd')->get('/zz-formats', fn(): string => app()->getLocale() . '|' . FormatHelper::locale());

    $this->get('/zz-formats')->assertContent('de|en-US');
});

it('falls back to the default language once the tenant no longer offers theirs', function (): void {
    $this->user->locale = 'en';
    NoerdLanguage::query()->where('code', 'de')->sole()->update(['is_default' => true, 'is_active' => true]);
    NoerdLanguage::query()->where('code', 'en')->sole()->update(['is_active' => false]);

    $this->get('/zz-locale')->assertContent('de');

    expect($this->user->fresh()->locale)->toBe('en');
});

it('keeps the language of the person where no languages are set up', function (): void {
    $this->user->locale = 'de';
    NoerdLanguage::query()->toBase()->delete();

    $this->get('/zz-locale')->assertContent('de');
});
