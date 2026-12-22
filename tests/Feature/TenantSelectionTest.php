<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Noerd\Exceptions\MissingTenantContextException;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Services\TenantContextService;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function zzSelectionUser(NoerdTenant ...$tenants): NoerdUser
{
    $user = NoerdUser::factory()->create();

    foreach ($tenants as $tenant) {
        $user->tenants()->attach($tenant->id);
    }

    return $user;
}

it('reads the tenant of a signed-in person from their stored selection, not from the session', function (): void {
    [$first, $second] = NoerdTenant::factory()->count(2)->create();
    $user = zzSelectionUser($first, $second);
    $user->selected_tenant_id = $first->id;
    NoerdAuth::guard()->setUser($user);

    $user->setting->update(['selected_tenant_id' => $second->id]);

    expect(TenantHelper::currentTenantId())->toBe($second->id)
        ->and(TenantHelper::getSelectedTenant()?->id)->toBe($second->id);
});

it('stores a switch with the person, so every channel follows it', function (): void {
    [$first, $second] = NoerdTenant::factory()->count(2)->create();
    $user = zzSelectionUser($first, $second);
    NoerdAuth::guard()->setUser($user);

    TenantHelper::setSelectedTenantId($second->id);

    expect($user->userSetting()->value('selected_tenant_id'))->toBe($second->id);
});

it('keeps a pinned session in its own tenant and leaves the stored selection alone', function (): void {
    [$first, $second] = NoerdTenant::factory()->count(2)->create();
    $user = zzSelectionUser($first, $second);
    $user->selected_tenant_id = $first->id;

    TenantHelper::pin($second->id);
    NoerdAuth::guard()->login($user);
    TenantHelper::setSelectedTenantId($second->id);

    expect(TenantHelper::currentTenantId())->toBe($second->id)
        ->and($user->userSetting()->value('selected_tenant_id'))->toBe($first->id);

    TenantHelper::clear();

    expect(TenantHelper::pinned())->toBeFalse()
        ->and(TenantHelper::currentTenantId())->toBe($first->id);
});

it('lets the context of a request, job or command win over the selection', function (): void {
    [$first, $second] = NoerdTenant::factory()->count(2)->create();
    $user = zzSelectionUser($first, $second);
    $user->selected_tenant_id = $first->id;
    NoerdAuth::guard()->setUser($user);

    expect(TenantContextService::run($second->id, fn(): int => TenantHelper::requireTenantId()))->toBe($second->id)
        ->and(TenantHelper::requireTenantId())->toBe($first->id);
});

it('refuses to name a tenant where none is known', function (): void {
    TenantHelper::requireTenantId();
})->throws(MissingTenantContextException::class);
