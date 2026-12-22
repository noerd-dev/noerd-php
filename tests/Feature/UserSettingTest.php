<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Models\NoerdUserSetting;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

describe('the settings of an account', function (): void {
    it('starts on first use, in English', function (): void {
        $user = NoerdUser::factory()->create();

        expect($user->setting->locale)->toBe('en')
            ->and($user->fresh()->setting->id)->toBe($user->setting->id);
    });

    it('leaves with the account', function (): void {
        $user = NoerdUser::factory()->create();
        $settingId = $user->setting->id;

        $user->delete();

        expect(NoerdUserSetting::query()->whereKey($settingId)->exists())->toBeFalse();
    });
});

describe('the selection in the session', function (): void {
    it('holds the tenant and the app until it is cleared', function (): void {
        $tenant = NoerdTenant::factory()->create();
        TenantHelper::setSelectedTenantId($tenant->id);
        TenantHelper::setSelectedApp('ZZAPP');

        expect(TenantHelper::getSelectedTenant()?->is($tenant))->toBeTrue()
            ->and(TenantHelper::getSelectedApp())->toBe('ZZAPP');

        TenantHelper::clear();

        expect(TenantHelper::hasTenant())->toBeFalse()
            ->and(TenantHelper::getSelectedTenant())->toBeNull()
            ->and(TenantHelper::getSelectedApp())->toBeNull();
    });

    it('takes no app name that could leave the folder of the app configs', function (string $name): void {
        TenantHelper::setSelectedApp('ZZAPP');

        TenantHelper::setSelectedApp($name);

        expect(TenantHelper::getSelectedApp())->toBe('ZZAPP');
    })->with(['a parent folder' => '../setup', 'a path' => 'zz/app', 'nothing' => '']);
});

describe('the selected tenant of an account', function (): void {
    it('is stored for another person without touching the session', function (): void {
        [$own, $tenant] = NoerdTenant::factory()->count(2)->create();
        $this->actingAs(NoerdUser::factory()->create());
        TenantHelper::setSelectedTenantId($own->id);
        $user = NoerdUser::factory()->create();

        $user->selected_tenant_id = $tenant->id;

        expect($user->selected_tenant_id)->toBe($tenant->id)
            ->and($user->fresh()->selected_tenant_id)->toBe($tenant->id)
            ->and(TenantHelper::getSelectedTenantId())->toBe($own->id);
    });

    it('is stored without touching the session while nobody is signed in', function (): void {
        $user = NoerdUser::factory()->create();
        $tenant = NoerdTenant::factory()->create();

        $user->selected_tenant_id = $tenant->id;

        expect(TenantHelper::getSelectedTenantId())->toBeNull()
            ->and($user->fresh()->selected_tenant_id)->toBe($tenant->id);
    });

    it('is read from the account, whatever tenant the session names', function (): void {
        [$tenant, $other] = NoerdTenant::factory()->count(2)->create();
        $user = NoerdUser::factory()->create(['selected_tenant_id' => $tenant->id]);
        TenantHelper::setSelectedTenantId($other->id);

        expect($user->fresh()->selected_tenant_id)->toBe($tenant->id);
    });

    it('is the tenant of the session for the signed-in person', function (): void {
        $user = NoerdUser::factory()->create();
        $tenant = NoerdTenant::factory()->create();
        $this->actingAs($user);

        $user->selected_tenant_id = $tenant->id;

        expect(TenantHelper::getSelectedTenantId())->toBe($tenant->id)
            ->and($user->fresh()->selected_tenant_id)->toBe($tenant->id);
    });
});

describe('the tenant of a sign-in', function (): void {
    beforeEach(function (): void {
        [$this->first, $this->second, $this->foreign] = NoerdTenant::factory()->count(3)->create();
        $this->user = NoerdUser::factory()->create();
        $this->user->tenants()->attach([$this->first->id, $this->second->id]);
    });

    it('is the one the person selected', function (): void {
        $this->user->selected_tenant_id = $this->second->id;

        NoerdAuth::guard()->login($this->user);

        expect(TenantHelper::getSelectedTenantId())->toBe($this->second->id);
    });

    it('is their first one while they selected none they belong to', function (bool $selected, bool $superAdmin): void {
        $this->user->forceFill(['super_admin' => $superAdmin])->save();
        $this->user->selected_tenant_id = $selected ? $this->foreign->id : null;

        NoerdAuth::guard()->login($this->user);

        expect(TenantHelper::getSelectedTenantId())->toBe($this->first->id);
    })->with([
        'no selection' => [false, false],
        'a tenant without a membership' => [true, false],
        'a tenant a super admin is no member of' => [true, true],
    ]);
});
