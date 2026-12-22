<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Noerd\Enums\Profile;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    Route::middleware(['web', 'noerd.setup'])->get('/zz-setup', fn(): string => 'setup');
});

it('sends a guest to the login', function (): void {
    $this->get('/zz-setup')->assertRedirect(route('noerd.login'));
});

it('tells a person without any tenant so', function (): void {
    $this->actingAs(NoerdUser::factory()->create());

    $this->get('/zz-setup')->assertRedirect(route('noerd.no-tenant'));
});

it('refuses a member who is no administrator and leaves them in their app', function (): void {
    $this->actingAs(createNoerdUserForApp('ZZAPP', profile: Profile::User));

    $this->get('/zz-setup')->assertForbidden();

    expect(TenantHelper::getSelectedApp())->toBe('ZZAPP');
});

it('opens the setup app to an administrator', function (bool $superAdmin, Profile $profile): void {
    $user = createNoerdUserForApp('ZZAPP', profile: $profile);
    $user->forceFill(['super_admin' => $superAdmin])->save();
    $this->actingAs($user);

    $this->get('/zz-setup')->assertOk()->assertContent('setup');

    expect(TenantHelper::getSelectedApp())->toBe(TenantHelper::SETUP_APP);
})->with([
    'of the tenant' => [false, Profile::Admin],
    'of the installation' => [true, Profile::User],
]);

it('selects the first tenant of an administrator who selected none', function (): void {
    NoerdTenant::factory()->create();
    $user = NoerdUser::factory()->adminUser()->create();
    $tenantId = (int) $user->tenants()->sole()->id;
    $this->actingAs($user);
    TenantHelper::setSelectedTenantId(null);

    $this->get('/zz-setup')->assertOk();

    expect(TenantHelper::getSelectedTenantId())->toBe($tenantId);
});
