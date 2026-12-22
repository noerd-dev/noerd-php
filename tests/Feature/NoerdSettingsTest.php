<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Noerd\Models\NoerdLanguage;
use Noerd\Models\NoerdSettings;
use Noerd\Models\NoerdTenant;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenant = NoerdTenant::factory()->create();
});

it('starts a new user in the chosen default language only while it is active', function (): void {
    $german = addTenantLanguage($this->tenant->id, 'de');
    NoerdSettings::updateForTenant(['default_language' => 'de'], $this->tenant->id);

    expect(inTenant($this->tenant, NoerdSettings::defaultUserLanguage(...)))->toBe('de');

    inTenant($this->tenant, fn() => $german->update(['is_active' => false]));

    expect(inTenant($this->tenant, NoerdSettings::defaultUserLanguage(...)))->toBe('en');
});

it('offers the default language while no language is active', function (): void {
    inTenant($this->tenant, fn() => NoerdLanguage::query()->sole()->update(['is_active' => false]));

    expect(inTenant($this->tenant, NoerdSettings::userLanguageOptions(...)))->toBe(['en' => 'en'])
        ->and(inTenant($this->tenant, NoerdSettings::defaultUserLanguage(...)))->toBe('en');
});
