<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Noerd\Enums\Profile;
use Noerd\Helpers\LandingPage;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdApp;
use Noerd\Models\NoerdTenant;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    Route::get('zz-landing', fn(): string => 'ok')->name('zz.landing');
    Route::getRoutes()->refreshNameLookups();
    $this->user = createNoerdUserForApp('ZZLAND', profile: Profile::User, appAttributes: ['route' => 'zz.landing']);
    $this->tenant = NoerdTenant::findOrFail($this->user->selected_tenant_id);
    $this->second = function (array $attributes = [], bool $hidden = false): void {
        $app = NoerdApp::factory()->create(['name' => 'ZZMORE', 'route' => 'zz.landing', ...$attributes]);
        $this->tenant->tenantApps()->attach($app->id, ['is_hidden' => $hidden]);
        TenantHelper::clearCache();
    };
    $this->actingAs($this->user);
});

it('opens the only app of a person at once', function (): void {
    expect(LandingPage::path())->toBe('/zz-landing')
        ->and(TenantHelper::getSelectedApp())->toBe('ZZLAND');
});

it('counts no app the person cannot open', function (array $attributes, bool $hidden): void {
    ($this->second)($attributes, $hidden);

    expect(LandingPage::path())->toBe('/zz-landing');
})->with([
    'hidden' => [[], true],
    'inactive' => [['is_active' => false], false],
    'not installed' => [['route' => 'zz.nowhere'], false],
]);

it('shows the overview to a person with several apps, an administrator and a guest', function (): void {
    $overview = route('noerd.apps', absolute: false);
    ($this->second)();
    expect(LandingPage::path())->toBe($overview);

    $this->actingAs(createNoerdUserForApp('ZZADMINLAND', profile: Profile::Admin, appAttributes: ['route' => 'zz.landing']));
    expect(LandingPage::path())->toBe($overview);

    auth('noerd')->logout();
    expect(LandingPage::path())->toBe($overview);
});
