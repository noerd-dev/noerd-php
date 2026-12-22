<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Noerd\Helpers\AccessHelper;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Services\RequestStateService;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function zzCountQueries(Closure $callback): int
{
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });
    $callback();

    return $queries;
}

it('reads a membership and the apps of a tenant once however often they are checked', function (): void {
    $user = createNoerdUserForApp('ZZREMEMBER');
    $tenantId = $user->selected_tenant_id;

    $queries = zzCountQueries(function () use ($user, $tenantId): void {
        foreach (range(1, 10) as $ignored) {
            expect($user->canAccessTenant($tenantId))->toBeTrue()
                ->and(AccessHelper::assignedApps($tenantId))->toContain('ZZREMEMBER');
        }
    });

    expect($queries)->toBeLessThanOrEqual(3);
});

it('sees a membership taken away through the pivot at once', function (): void {
    $user = createNoerdUserForApp('ZZREMEMBER');
    $tenantId = $user->selected_tenant_id;

    expect($user->canAccessTenant($tenantId))->toBeTrue();

    DB::table('noerd_tenant_user')->where('user_id', $user->id)->where('tenant_id', $tenantId)->delete();

    expect($user->canAccessTenant($tenantId))->toBeFalse();
});

it('sees an app assigned or removed at once', function (): void {
    $user = createNoerdUserForApp('ZZREMEMBER');
    $tenant = NoerdTenant::query()->findOrFail($user->selected_tenant_id);

    expect(AccessHelper::assignedApps($tenant->id))->not->toContain('ZZOTHER');

    ensureTenantApp('ZZOTHER');
    $tenant->assignApp('ZZOTHER');

    expect(AccessHelper::assignedApps($tenant->id))->toContain('ZZOTHER');

    $tenant->removeApp('ZZOTHER');

    expect(AccessHelper::assignedApps($tenant->id))->not->toContain('ZZOTHER');
});

it('forgets what a rolled back transaction read', function (): void {
    $user = createNoerdUserForApp('ZZREMEMBER');
    $stranger = NoerdUser::factory()->create();
    $tenant = NoerdTenant::query()->findOrFail($user->selected_tenant_id);

    expect($stranger->canAccessTenant($tenant->id))->toBeFalse();

    try {
        DB::transaction(function () use ($stranger, $tenant): void {
            $tenant->addMember($stranger, null);
            expect($stranger->canAccessTenant($tenant->id))->toBeTrue();

            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }

    expect($stranger->canAccessTenant($tenant->id))->toBeFalse();
});

it('reads anew in the next request or job', function (): void {
    $user = createNoerdUserForApp('ZZREMEMBER');
    $tenantId = $user->selected_tenant_id;
    $user->canAccessTenant($tenantId);

    app()->forgetScopedInstances();

    expect(zzCountQueries(fn() => $user->canAccessTenant($tenantId)))->toBe(1);
});

it('reads the members of a tenant once while many people are checked', function (): void {
    $tenant = NoerdTenant::factory()->create();
    $members = NoerdUser::factory()->count(3)->create();
    $stranger = NoerdUser::factory()->create();
    $tenant->users()->attach($members->pluck('id'));
    $answers = [];

    $queries = zzCountQueries(function () use ($members, $stranger, $tenant, &$answers): void {
        $answers = RequestStateService::rememberingPeople(fn(): array => $members->push($stranger)->map(fn(NoerdUser $user): bool => $user->canAccessTenant($tenant->id))->all());
    });

    expect($answers)->toBe([true, true, true, false])
        ->and($queries)->toBe(1);
});

it('reads only the own membership while one person is checked', function (): void {
    $tenant = NoerdTenant::factory()->create();
    $members = NoerdUser::factory()->count(3)->create();
    $tenant->users()->attach($members->pluck('id'));
    $read = [];
    DB::listen(function (QueryExecuted $query) use (&$read): void {
        $read[] = $query->bindings;
    });

    expect($members[0]->canAccessTenant($tenant->id))->toBeTrue()
        ->and($read)->toHaveCount(1)
        ->and($read[0])->toContain($members[0]->id);
});
