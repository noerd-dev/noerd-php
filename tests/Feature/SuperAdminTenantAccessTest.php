<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Noerd\Enums\Profile;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('works only in the tenants of the memberships', function (bool $superAdmin, Profile $profile, bool $administers): void {
    [$member, $foreign] = NoerdTenant::factory()->count(2)->create();
    $user = NoerdUser::factory()->create();
    $user->forceFill(['super_admin' => $superAdmin])->save();
    $user->tenants()->attach($member->id, ['profile_key' => $profile->value]);

    expect($user->accessibleTenants()->pluck('id')->all())->toBe([$member->id])
        ->and($user->canAccessTenant($member->id))->toBeTrue()
        ->and($user->canAccessTenant($foreign->id))->toBeFalse()
        ->and($user->isAdmin($member->id))->toBe($administers)
        ->and($user->isAdmin($foreign->id))->toBeFalse()
        ->and($user->administeredTenants()->pluck('id')->all())->toBe($administers ? [$member->id] : []);
})->with([
    'a tenant admin' => [false, Profile::Admin, true],
    'a super admin with the admin profile' => [true, Profile::Admin, true],
    'a super admin with the user profile' => [true, Profile::User, false],
]);

it('names the super admin before the profile in the tenant', function (bool $superAdmin, ?Profile $profile, array $expected): void {
    $tenant = NoerdTenant::factory()->create();
    $user = NoerdUser::factory()->create();
    $user->forceFill(['super_admin' => $superAdmin])->save();

    if ($profile !== null) {
        $user->tenants()->attach($tenant->id, ['profile_key' => $profile->value]);
    }

    expect(inTenant($tenant, fn(): array => $user->profile_for_tenant))->toBe($expected);
})->with([
    'a super admin with a membership' => [true, Profile::Admin, ['badge' => 'Super Admin', 'text' => 'Admin']],
    'a super admin without one' => [true, null, ['badge' => 'Super Admin', 'text' => '']],
    'a tenant admin' => [false, Profile::Admin, ['badge' => 'Admin', 'text' => '']],
]);

it('makes nobody a super admin by mass assignment', function (): void {
    $user = NoerdUser::factory()->create();

    $user->fill(['super_admin' => true])->save();

    expect($user->fresh()->isSuperAdmin())->toBeFalse();
});
