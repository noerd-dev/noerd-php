<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Noerd\Enums\Profile;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Services\ImpersonationService;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenantA = NoerdTenant::factory()->create(['name' => 'A']);
    $this->tenantB = NoerdTenant::factory()->create(['name' => 'B']);
    $this->tenantC = NoerdTenant::factory()->create(['name' => 'C']);

    $this->admin = NoerdUser::factory()->create();
    $this->admin->tenants()->attach($this->tenantA->id, ['profile_key' => Profile::Admin->value]);
    $this->admin->tenants()->attach($this->tenantC->id, ['profile_key' => Profile::Admin->value]);

    $this->target = NoerdUser::factory()->create();
    $this->target->tenants()->attach($this->tenantA->id, ['profile_key' => Profile::User->value]);
    $this->target->tenants()->attach($this->tenantB->id, ['profile_key' => Profile::Admin->value]);
    $this->target->tenants()->attach($this->tenantC->id, ['profile_key' => Profile::User->value]);
    $this->target->setting->update(['selected_tenant_id' => $this->tenantB->id]);

    $this->actingAs($this->admin);
});

it('allows an impersonation only from a selected tenant the administrator administers', function (): void {
    expect(ImpersonationService::allows($this->admin, $this->target, $this->tenantA->id))->toBeTrue()
        ->and(ImpersonationService::allows($this->admin, $this->target, $this->tenantC->id))->toBeTrue()
        ->and(ImpersonationService::allows($this->admin, $this->target, $this->tenantB->id))->toBeFalse();

    TenantHelper::setSelectedTenantId(null);

    expect(ImpersonationService::allows($this->admin, $this->target))->toBeFalse();
});

it('refuses a target that is no member of the selected tenant, for a super admin as well', function (): void {
    $super = NoerdUser::factory()->superAdmin()->create();
    $memberOfBOnly = NoerdUser::factory()->create();
    $memberOfBOnly->tenants()->attach($this->tenantB->id, ['profile_key' => Profile::User->value]);

    expect(ImpersonationService::allows($super, $memberOfBOnly, $this->tenantA->id))->toBeFalse()
        ->and(ImpersonationService::allows($super, $memberOfBOnly, $this->tenantB->id))->toBeTrue();
});

it('leaves the stored tenant selection of the person untouched', function (): void {
    TenantHelper::setSelectedTenantId($this->tenantA->id);
    $stored = fn(): int => (int) $this->target->userSetting()->value('selected_tenant_id');

    ImpersonationService::start($this->target);

    expect($stored())->toBe($this->tenantB->id);

    ImpersonationService::stop();

    expect($stored())->toBe($this->tenantB->id);
});

it('returns the administrator to the tenant the impersonation was bound to', function (): void {
    TenantHelper::setSelectedTenantId($this->tenantC->id);

    ImpersonationService::start($this->target);

    expect(NoerdAuth::id())->toBe($this->target->id)
        ->and(ImpersonationService::impersonatorId())->toBe($this->admin->id);

    ImpersonationService::stop();

    expect(NoerdAuth::id())->toBe($this->admin->id)
        ->and(ImpersonationService::active())->toBeFalse()
        ->and(ImpersonationService::pinnedTenantId())->toBeNull()
        ->and(TenantHelper::getSelectedTenantId())->toBe($this->tenantC->id);
});

it('lets a super admin impersonate in a tenant without membership and returns to their own tenant', function (): void {
    $own = NoerdTenant::factory()->create(['name' => 'Own']);
    $super = NoerdUser::factory()->superAdmin()->create();
    $super->tenants()->attach($own->id, ['profile_key' => Profile::User->value]);
    $this->actingAs($super);
    TenantHelper::setSelectedTenantId($own->id);

    expect($super->canAccessTenant($this->tenantA->id))->toBeFalse()
        ->and(ImpersonationService::allows($super, $this->target, $this->tenantA->id))->toBeTrue();

    ImpersonationService::start($this->target, $this->tenantA->id);

    expect(ImpersonationService::pinnedTenantId())->toBe($this->tenantA->id)
        ->and(TenantHelper::getSelectedTenantId())->toBe($this->tenantA->id);

    ImpersonationService::stop();

    expect(NoerdAuth::user()?->is($super))->toBeTrue()
        ->and(TenantHelper::getSelectedTenantId())->toBe($own->id);
});
