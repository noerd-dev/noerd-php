<?php

declare(strict_types=1);

use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Noerd\Enums\Profile;
use Noerd\Helpers\AccessHelper;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Services\ProfileRegistryService;
use Noerd\Tests\Support\CreatesProfileUsers;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, CreatesProfileUsers::class);

it('falls back to the profile baseline while a gate answers null', function (): void {
    $user = $this->createNoerdUserWithProfile(Profile::User);
    $tenantId = (int) $user->selected_tenant_id;
    $this->actingAs($user);
    Gate::define(AccessHelper::OBJECT_READ_GATE, fn(?NoerdUser $user, string $modelClass): ?bool => $modelClass === NoerdTenant::class ? false : null);

    expect(AccessHelper::canReadObject(NoerdTenant::class))->toBeFalse()
        ->and(AccessHelper::canReadObject(NoerdUser::class))->toBeTrue()
        ->and(AccessHelper::canReadObjectAs($user, $tenantId, NoerdTenant::class))->toBeFalse()
        ->and(AccessHelper::canReadObjectAs($user, $tenantId, NoerdUser::class))->toBeTrue();
});

it('keeps a profile of a module closed where the gates have no opinion', function (): void {
    app(ProfileRegistryService::class)->register('ZZ_LIMITED', 'Zz Limited');
    $this->actingAs(createNoerdUserForApp('ZZ_PROBE', profile: 'ZZ_LIMITED'));
    Gate::define(AccessHelper::OBJECT_READ_GATE, fn(?NoerdUser $user, string $modelClass): ?bool => $modelClass === NoerdTenant::class ? false : null);
    Gate::define(AccessHelper::APP_GATE, fn(?NoerdUser $user, string $appName): ?bool => null);
    Gate::define(AccessHelper::ACTION_GATE, fn(?NoerdUser $user, string $actionKey): ?bool => null);

    expect(AccessHelper::canReadObject(NoerdUser::class))->toBeFalse()
        ->and(AccessHelper::canAccessApp('ZZ_PROBE'))->toBeFalse()
        ->and(AccessHelper::canPerformAction('zz_run'))->toBeFalse();
});

it('takes a gate response as its answer', function (): void {
    $this->actingAs($this->createNoerdUserWithProfile(Profile::User));
    Gate::define(AccessHelper::OBJECT_WRITE_GATE, fn(?NoerdUser $user, string $modelClass): Response => $modelClass === NoerdUser::class ? Response::allow() : Response::deny());

    expect(AccessHelper::canWriteObject(NoerdUser::class))->toBeTrue()
        ->and(AccessHelper::canWriteObject(NoerdTenant::class))->toBeFalse();
});
