<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('allows every named app to a member while no gate is defined', function (): void {
    $this->actingAs(NoerdUser::factory()->withExampleTenant()->create(), 'noerd');

    expect(Gate::has(AccessHelper::APP_GATE))->toBeFalse()
        ->and(AccessHelper::canAccessApp('ZZ_PROBE'))->toBeTrue()
        ->and(AccessHelper::canAccessApp(null))->toBeFalse()
        ->and(AccessHelper::canAccessApp(''))->toBeFalse();
});

it('hands the gate the app name in capitals, whatever case the caller used', function (string $name): void {
    $this->actingAs(NoerdUser::factory()->withExampleTenant()->create(), 'noerd');
    Gate::define(AccessHelper::APP_GATE, fn(?NoerdUser $user, string $appName): bool => $appName === 'ZZ_PROBE');

    expect(AccessHelper::canAccessApp($name))->toBeTrue();
})->with(['zz_probe', ' Zz_Probe ', 'ZZ_PROBE']);

it('answers for a named person in a named tenant without a session', function (): void {
    $member = createNoerdUserForApp('ZZ_PROBE');
    $tenantId = (int) $member->selected_tenant_id;
    $other = NoerdTenant::factory()->create();
    $other->assignApp('ZZ_PROBE');
    ensureTenantApp('ZZ_UNASSIGNED');

    expect(AccessHelper::canUseAppAs($member, $tenantId, 'zz_probe'))->toBeTrue()
        ->and(AccessHelper::canUseAppAs($member, $tenantId, 'ZZ_UNASSIGNED'))->toBeFalse()
        ->and(AccessHelper::canUseAppAs($member, $other->id, 'ZZ_PROBE'))->toBeFalse();
});

it('asks the gate for the named person inside the named tenant', function (): void {
    $member = createNoerdUserForApp('ZZ_PROBE');
    $tenantId = (int) $member->selected_tenant_id;
    TenantHelper::clear();
    $asked = [];
    Gate::define(AccessHelper::APP_GATE, function (?NoerdUser $user, string $appName) use (&$asked): bool {
        $asked[] = [$user?->id, TenantHelper::currentTenantId(), $appName];

        return false;
    });

    expect(AccessHelper::canUseAppAs($member, $tenantId, 'ZZ_PROBE'))->toBeFalse()
        ->and($asked)->toBe([[$member->id, $tenantId, 'ZZ_PROBE']]);
});

it('lets a person use an app only while the tenant has it and the gate allows it', function (): void {
    $this->actingAs(createNoerdUserForApp('ZZ_PROBE'));
    ensureTenantApp('ZZ_UNASSIGNED');

    expect(AccessHelper::canUseApp('zz_probe'))->toBeTrue()
        ->and(AccessHelper::canUseApp('ZZ_UNASSIGNED'))->toBeFalse()
        ->and(AccessHelper::canUseApp('ZZ_UNASSIGNED', 'ZZ_PROBE'))->toBeTrue();

    Gate::define(AccessHelper::APP_GATE, fn(): bool => false);

    expect(AccessHelper::canUseApp('ZZ_PROBE'))->toBeFalse();
});
