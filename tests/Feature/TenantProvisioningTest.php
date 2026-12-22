<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Noerd\Models\NoerdApp;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Services\TenantProvisioningService;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenantProvisioningService = app(TenantProvisioningService::class);
    $this->sales = ensureTenantApp('ZZ_SALES');
    $this->party = ensureTenantApp('ZZ_PARTY');
});

it('copies the apps of another tenant with their place and visibility', function (): void {
    $source = NoerdTenant::factory()->create(['name' => 'Source']);
    $source->assignApp($this->sales, ['sort_order' => 2]);
    $source->assignApp($this->party, ['is_hidden' => true, 'sort_order' => 1]);

    $tenant = $this->tenantProvisioningService->create('Acme', copyAppsFrom: $source);
    $pivot = fn(NoerdApp $app) => $tenant->tenantApps()->where('noerd_apps.id', $app->id)->first()->pivot;

    expect((bool) $pivot($this->party)->is_hidden)->toBeTrue()
        ->and((int) $pivot($this->party)->sort_order)->toBe(1)
        ->and((bool) $pivot($this->sales)->is_hidden)->toBeFalse()
        ->and((int) $pivot($this->sales)->sort_order)->toBe(2);
});

it('refuses to create a tenant', function (string $name, bool $multiple): void {
    config(['noerd.tenants.enabled' => $multiple]);
    NoerdTenant::factory()->create(['name' => 'First']);

    expect(fn() => $this->tenantProvisioningService->create($name))->toThrow(ValidationException::class);
})->with([
    'with a name that is too short' => ['AB', true],
    'with a name that is too long' => [str_repeat('A', 51), true],
    'as the second one of a project with one tenant' => ['Second', false],
]);

it('ensures a tenant once and adds administrator and apps to an existing one', function (): void {
    $admin = NoerdUser::factory()->create(['email' => 'ada@example.com']);

    $first = $this->tenantProvisioningService->ensure('Acme', apps: ['ZZ_SALES']);
    $second = $this->tenantProvisioningService->ensure('Acme', admin: 'ada@example.com', apps: ['ZZ_SALES', 'ZZ_PARTY']);
    $tenant = NoerdTenant::query()->where('name', 'Acme')->sole();

    expect($first->changes())->toHaveCount(2)
        ->and($second->changes())->toHaveCount(2)
        ->and($tenant->users()->whereKey($admin->id)->exists())->toBeTrue()
        ->and($tenant->tenantApps()->count())->toBe(2)
        ->and($this->tenantProvisioningService->ensure('Acme', admin: 'ada@example.com', apps: ['ZZ_SALES'])->changes())->toBe([]);
});

it('creates the tenant without an administrator nobody signs in as and says so', function (): void {
    $result = $this->tenantProvisioningService->ensure('Acme', admin: 'nobody@example.com');

    expect(NoerdTenant::query()->where('name', 'Acme')->exists())->toBeTrue()
        ->and($result->notices())->toBe(['No account signs in as "nobody@example.com" on this system — Acme gets no administrator.']);
});

it('deletes a tenant by name and skips an unknown one', function (): void {
    $tenant = NoerdTenant::factory()->create(['name' => 'Acme']);

    expect($this->tenantProvisioningService->delete('Nobody')->notices())->toBe(['No tenant named "Nobody" on this system — skipped.'])
        ->and($this->tenantProvisioningService->delete('Acme')->changes())->toBe(['Tenant Acme deleted.'])
        ->and(NoerdTenant::query()->whereKey($tenant->id)->exists())->toBeFalse();
});
