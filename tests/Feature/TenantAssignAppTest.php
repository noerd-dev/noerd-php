<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Noerd\Events\TenantAppAssigned;
use Noerd\Models\NoerdTenant;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    Event::fake([TenantAppAssigned::class]);

    $this->tenant = NoerdTenant::factory()->create();
    $this->first = ensureTenantApp('ZZ_ONE');
    $this->second = ensureTenantApp('ZZ_TWO');
});

it('gives the tenant an app once and announces it once', function (): void {
    expect($this->tenant->assignApp($this->first))->toBeTrue()
        ->and($this->tenant->assignApp($this->first))->toBeFalse()
        ->and($this->tenant->tenantApps()->pluck('name')->all())->toBe(['ZZ_ONE']);

    Event::assertDispatchedTimes(TenantAppAssigned::class, 1);
    Event::assertDispatched(TenantAppAssigned::class, fn(TenantAppAssigned $event): bool => $event->tenantId === $this->tenant->id && $event->appName === 'ZZ_ONE');
});

it('puts a new app behind the ones the tenant holds', function (): void {
    $this->tenant->assignApp($this->first, ['sort_order' => 7]);
    $this->tenant->assignApp($this->second);

    expect($this->tenant->tenantApps()->pluck('sort_order', 'noerd_apps.id')->all())
        ->toBe([$this->first->id => 7, $this->second->id => 8]);
});

it('accepts the app by id or by its name in any case and refuses an unknown id', function (): void {
    expect($this->tenant->assignApp($this->first->id))->toBeTrue()
        ->and($this->tenant->assignApp('zz_two'))->toBeTrue()
        ->and($this->tenant->assignApp(999999))->toBeFalse()
        ->and($this->tenant->tenantApps()->pluck('name')->all())->toBe(['ZZ_ONE', 'ZZ_TWO']);
});

it('refuses an unknown app name', function (): void {
    expect(fn() => $this->tenant->assignApp('ZZ_MISSING'))->toThrow(InvalidArgumentException::class, 'ZZ_MISSING')
        ->and($this->tenant->tenantApps()->count())->toBe(0);
    Event::assertNotDispatched(TenantAppAssigned::class);
});

it('keeps the pivot values handed in', function (): void {
    $this->tenant->assignApp($this->first, ['is_hidden' => true, 'sort_order' => 3]);

    $pivot = $this->tenant->tenantApps()->sole()->pivot;

    expect((bool) $pivot->is_hidden)->toBeTrue()
        ->and((int) $pivot->sort_order)->toBe(3);
});

it('lists the active apps of a tenant in their order', function (): void {
    $this->tenant->assignApp($this->first, ['sort_order' => 3]);
    $this->tenant->assignApp($this->second, ['sort_order' => 1]);
    $this->tenant->assignApp(ensureTenantApp('ZZ_THREE'), ['sort_order' => 2]);
    $this->tenant->assignApp(ensureTenantApp('ZZ_OFF', ['is_active' => false]), ['sort_order' => 0]);

    expect($this->tenant->tenantApps()->pluck('name')->all())->toBe(['ZZ_TWO', 'ZZ_THREE', 'ZZ_ONE']);
});
