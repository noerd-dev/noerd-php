<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Noerd\Models\NoerdApp;
use Noerd\Models\NoerdTenant;
use Noerd\Services\TenantAppAssignmentsService;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenantAppAssignmentsService = app(TenantAppAssignmentsService::class);
    $this->acme = NoerdTenant::factory()->create(['name' => 'Acme']);
    $this->globex = NoerdTenant::factory()->create(['name' => 'Globex']);
    ensureTenantApp('ZZ_SALES');
    ensureTenantApp('ZZ_PARTY');
    $this->appNames = fn(NoerdTenant $tenant): array => $tenant->tenantApps()->pluck('name')->all();
});

it('assigns apps by name to tenants named by id or name and reports each change once', function (): void {
    $result = $this->tenantAppAssignmentsService->assign(['zz_sales'], [(int) $this->acme->id, 'Globex']);

    expect(($this->appNames)($this->acme))->toBe(['ZZ_SALES'])
        ->and(($this->appNames)($this->globex))->toBe(['ZZ_SALES'])
        ->and($result->changes())->toHaveCount(2)
        ->and($this->tenantAppAssignmentsService->assign('ZZ_SALES', 'all')->changes())->toBe([]);
});

it('names the tenant of a change only while there are several', function (): void {
    expect($this->tenantAppAssignmentsService->assign('ZZ_SALES', ['Acme'])->changes())->toBe(['ZZ_SALES assigned to Acme.'])
        ->and($this->tenantAppAssignmentsService->remove('ZZ_SALES', ['Acme'])->changes())->toBe(['ZZ_SALES removed from Acme.']);

    $this->globex->delete();

    expect($this->tenantAppAssignmentsService->assign('ZZ_SALES', 'all', hidden: true)->changes())->toBe(['ZZ_SALES assigned (hidden).'])
        ->and($this->tenantAppAssignmentsService->remove('ZZ_SALES')->changes())->toBe(['ZZ_SALES removed.']);
});

it('removes only from the tenants it names', function (): void {
    $this->tenantAppAssignmentsService->assign('ZZ_SALES', 'all');

    $this->tenantAppAssignmentsService->remove('ZZ_SALES', ['Acme']);

    expect(($this->appNames)($this->acme))->toBe([])
        ->and(($this->appNames)($this->globex))->toBe(['ZZ_SALES']);
});

it('skips what this system does not hold with a notice', function (): void {
    NoerdTenant::factory()->count(2)->create(['name' => 'Twin']);

    $result = $this->tenantAppAssignmentsService->assign(['ZZ_SALES', 'ZZ_NOPE'], ['Acme', 'Nobody', 'Twin', 99999]);

    expect(($this->appNames)($this->acme))->toBe(['ZZ_SALES'])
        ->and($result->notices())->toBe([
            'No app named ZZ_NOPE on this system — skipped.',
            'No tenant named "Nobody" on this system — skipped.',
            'Several tenants are named "Twin" — skipped.',
            'No tenant with id 99999 on this system — skipped.',
        ]);
});

it('offers the active apps the tenant does not hold and names the unknown ones', function (): void {
    ensureTenantApp('ZZ_OFF', ['is_active' => false]);
    $this->tenantAppAssignmentsService->assign('ZZ_SALES', ['Acme']);

    expect(array_map(fn(NoerdApp $app): string => $app->name, $this->tenantAppAssignmentsService->installable($this->acme)))
        ->toContain('ZZ_PARTY')
        ->not->toContain('ZZ_SALES')
        ->not->toContain('ZZ_OFF')
        ->and($this->tenantAppAssignmentsService->unknown(['zz_sales', 'ZZ_OFF', 'ZZ_NOPE']))->toBe(['ZZ_OFF', 'ZZ_NOPE']);
});
