<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Noerd\Helpers\CurrencyHelper;
use Noerd\Helpers\Locales;
use Noerd\Models\NoerdApp;
use Noerd\Models\NoerdSettings;
use Noerd\Models\NoerdUser;
use Noerd\Models\NoerdUserSetting;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('makes an active app, found by its name in any case', function (): void {
    $app = NoerdApp::factory()->create();

    expect($app->name)->toBe(mb_strtoupper($app->name))
        ->and($app->is_active)->toBeTrue()
        ->and(NoerdApp::query()->namedAny([mb_strtolower($app->name)])->pluck('id')->all())->toBe([$app->id])
        ->and(NoerdApp::factory()->inactive()->create()->is_active)->toBeFalse();
});

it('makes tenant settings with the default formats, unless others are named', function (): void {
    $settings = NoerdSettings::factory()->create();

    expect($settings->currency)->toBe(CurrencyHelper::DEFAULT_CURRENCY)
        ->and($settings->locale)->toBe(Locales::DEFAULT);

    $custom = NoerdSettings::factory()->withCurrency('CHF')->withLocale('de-CH')->create();

    expect($custom->currency)->toBe('CHF')
        ->and($custom->locale)->toBe('de-CH');
});

it('makes user settings with a supported formatting locale, unless none is named', function (): void {
    $setting = NoerdUserSetting::factory()->create();

    expect(Locales::isSupported($setting->format_locale))->toBeTrue()
        ->and(NoerdUserSetting::factory()->withFormatLocale(null)->create()->format_locale)->toBeNull();
});

it('makes a super admin only through its state', function (): void {
    expect(NoerdUser::factory()->superAdmin()->create()->fresh()->isSuperAdmin())->toBeTrue()
        ->and(NoerdUser::factory()->create()->fresh()->isSuperAdmin())->toBeFalse();
});
