<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Noerd\Events\TenantAppAssigned;
use Noerd\Events\TenantCreated;
use Noerd\Exceptions\MissingTenantContextException;
use Noerd\Exceptions\TenantMismatchException;
use Noerd\Models\NoerdApp;
use Noerd\Models\NoerdCollection;
use Noerd\Models\NoerdTenant;
use Noerd\Services\TenantContextService;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function zzGuardCollection(array $attributes = []): NoerdCollection
{
    return NoerdCollection::query()->create([
        'collection_key' => 'ZZ_' . fake()->unique()->numerify('####'),
        'name' => 'Guard',
        ...$attributes,
    ]);
}

it('refuses a record of another tenant inside a tenant context', function (): void {
    [$mine, $other] = NoerdTenant::factory()->count(2)->create();

    inTenant($mine, fn(): NoerdCollection => zzGuardCollection(['tenant_id' => $other->id]));
})->throws(TenantMismatchException::class);

it('refuses a record that names its tenant outside of any context and says how to write it', function (): void {
    $tenant = NoerdTenant::factory()->create();

    expect(fn(): NoerdCollection => zzGuardCollection(['tenant_id' => $tenant->id]))
        ->toThrow(MissingTenantContextException::class, "TenantContextService::run({$tenant->id}");
});

it('refuses to move a record to another tenant', function (): void {
    [$mine, $other] = NoerdTenant::factory()->count(2)->create();

    inTenant($mine, function () use ($other): void {
        $collection = zzGuardCollection();
        $collection->forceFill(['tenant_id' => $other->id])->save();
    });
})->throws(TenantMismatchException::class);

it('writes and moves records of any tenant in system mode', function (): void {
    [$mine, $other] = NoerdTenant::factory()->count(2)->create();

    $collection = inTenant($mine, fn(): NoerdCollection => TenantContextService::system(fn(): NoerdCollection => zzGuardCollection(['tenant_id' => $other->id])));

    expect($collection->tenant_id)->toBe($other->id);

    TenantContextService::system(fn(): bool => $collection->forceFill(['tenant_id' => $mine->id])->save());

    expect($collection->refresh()->tenant_id)->toBe($mine->id);
});

it('creates a factory record inside the tenant it names', function (): void {
    [$mine, $other] = NoerdTenant::factory()->count(2)->create();

    $collection = inTenant($mine, fn(): NoerdCollection => NoerdCollection::factory()->create(['tenant_id' => $other->id]));

    expect($collection->tenant_id)->toBe($other->id);
});

it('creates several factory records at once, each in its tenant', function (): void {
    $tenant = NoerdTenant::factory()->create();
    $before = NoerdCollection::query()->ofTenant($tenant->id)->count();

    NoerdCollection::factory()->count(3)->create(['tenant_id' => $tenant->id]);

    expect(NoerdCollection::query()->ofTenant($tenant->id)->count())->toBe($before + 3);
});

it('fires the events of a tenant inside its context', function (): void {
    $seen = [];
    Event::listen(TenantCreated::class, function (TenantCreated $event) use (&$seen): void {
        $seen['created'] = [$event->tenantId, TenantContextService::current()];
    });
    Event::listen(TenantAppAssigned::class, function (TenantAppAssigned $event) use (&$seen): void {
        $seen['app'] = [$event->tenantId, TenantContextService::current()];
    });

    $tenant = NoerdTenant::factory()->create();
    $tenant->assignApp(NoerdApp::factory()->create());

    expect($seen)->toBe([
        'created' => [$tenant->id, $tenant->id],
        'app' => [$tenant->id, $tenant->id],
    ]);
});
