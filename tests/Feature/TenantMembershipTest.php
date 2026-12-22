<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Noerd\Enums\Profile;
use Noerd\Events\TenantMemberRemoved;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\TenantHelper;
use Noerd\Helpers\TenantUsers;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Services\ProfileRegistryService;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenant = NoerdTenant::factory()->create();
    $this->user = NoerdUser::factory()->create();
});

it('adds a member once', function (): void {
    expect($this->tenant->addMember($this->user, Profile::User->value))->toBeTrue()
        ->and($this->tenant->addMember($this->user, Profile::Admin->value))->toBeFalse()
        ->and($this->user->tenants()->sole()->pivot->profile_key)->toBe(Profile::User->value);
});

it('selects the first tenant of an account, never a later one', function (): void {
    $this->tenant->addMember($this->user, Profile::User->value);

    expect(NoerdUser::find($this->user->id)->selected_tenant_id)->toBe($this->tenant->id);

    NoerdTenant::factory()->create()->addMember($this->user, Profile::User->value);

    expect(NoerdUser::find($this->user->id)->selected_tenant_id)->toBe($this->tenant->id);
});

it('removes a member once, announces it once and keeps the account', function (): void {
    $this->tenant->addMember($this->user, Profile::User->value);
    Event::fake([TenantMemberRemoved::class]);

    expect($this->tenant->removeMember($this->user))->toBeTrue()
        ->and($this->tenant->removeMember($this->user))->toBeFalse()
        ->and(NoerdUser::query()->whereKey($this->user->id)->exists())->toBeTrue();

    Event::assertDispatchedTimes(TenantMemberRemoved::class, 1);
});

it('changes the profile of a member only', function (): void {
    expect($this->tenant->setMemberProfile($this->user, Profile::Admin->value))->toBeFalse();

    $this->tenant->addMember($this->user, Profile::User->value);

    expect($this->tenant->setMemberProfile($this->user, Profile::Admin->value))->toBeTrue()
        ->and($this->user->tenants()->sole()->pivot->profile_key)->toBe(Profile::Admin->value);
});

it('accepts every registered profile and no profile, but refuses an unknown one', function (): void {
    app(ProfileRegistryService::class)->register('ZZ_PROFILE', 'Zz Profile');

    expect($this->tenant->addMember($this->user, 'ZZ_PROFILE'))->toBeTrue()
        ->and($this->tenant->setMemberProfile($this->user, null))->toBeTrue()
        ->and(fn() => $this->tenant->setMemberProfile($this->user, 'ZZ_UNKNOWN'))->toThrow(InvalidArgumentException::class)
        ->and(fn() => $this->tenant->addMember(NoerdUser::factory()->create(), 'ZZ_UNKNOWN'))->toThrow(InvalidArgumentException::class);
});

it('knows the only administrator of a tenant', function (): void {
    $other = NoerdUser::factory()->create();
    $this->tenant->addMember($this->user, Profile::Admin->value);
    $this->tenant->addMember($other, Profile::User->value);

    expect($this->tenant->isLastAdmin($this->user))->toBeTrue()
        ->and($this->tenant->isLastAdmin($other))->toBeFalse()
        ->and($this->tenant->wouldLoseLastAdmin($this->user, Profile::User->value))->toBeTrue()
        ->and($this->tenant->wouldLoseLastAdmin($this->user))->toBeTrue()
        ->and($this->tenant->wouldLoseLastAdmin($this->user, Profile::Admin->value))->toBeFalse();

    $this->tenant->setMemberProfile($other, Profile::Admin->value);

    expect($this->tenant->isLastAdmin($this->user))->toBeFalse()
        ->and($this->tenant->wouldLoseLastAdmin($this->user, Profile::User->value))->toBeFalse();
});

it('selects another tenant of the account when the membership of the selected one ends', function (): void {
    $other = NoerdTenant::factory()->create();
    $colleague = NoerdUser::factory()->create();
    $this->tenant->addMember($this->user, Profile::User->value);
    $this->tenant->addMember($colleague, Profile::User->value);
    $other->addMember($this->user, Profile::User->value);
    $this->user->selected_tenant_id = $this->tenant->id;
    $colleague->selected_tenant_id = $this->tenant->id;

    $this->tenant->removeMember($this->user);

    expect(NoerdUser::find($this->user->id)->selected_tenant_id)->toBe($other->id)
        ->and($this->user->selected_tenant_id)->toBe($other->id)
        ->and(NoerdUser::find($colleague->id)->selected_tenant_id)->toBe($this->tenant->id);

    $other->removeMember($this->user);

    expect(NoerdUser::find($this->user->id)->selected_tenant_id)->toBeNull();
});

it('keeps a selection of another tenant when the membership ends', function (): void {
    $other = NoerdTenant::factory()->create();
    $this->tenant->addMember($this->user, Profile::User->value);
    $other->addMember($this->user, Profile::User->value);
    $this->user->selected_tenant_id = $other->id;

    $this->tenant->removeMember($this->user);

    expect(NoerdUser::find($this->user->id)->selected_tenant_id)->toBe($other->id);
});

it('moves a signed-in member on to a remaining tenant, without the app they were in', function (): void {
    $other = NoerdTenant::factory()->create();
    $this->tenant->addMember($this->user, Profile::User->value);
    $other->addMember($this->user, Profile::User->value);
    $this->actingAs($this->user, NoerdAuth::GUARD);
    TenantHelper::setSelectedTenantId($this->tenant->id);
    TenantHelper::setSelectedApp('ZZAPP');

    $this->tenant->removeMember($this->user);

    expect(TenantHelper::getSelectedTenantId())->toBe($other->id)
        ->and(TenantHelper::getSelectedApp())->toBeNull();
});

it('offers the members of the current tenant alone as assignees', function (): void {
    $this->tenant->addMember(NoerdUser::factory()->create(['name' => 'Anna']), null);
    $this->tenant->addMember(NoerdUser::factory()->create(['name' => 'Bert']), null);
    NoerdUser::factory()->withExampleTenant()->create(['name' => 'Annabel of another tenant']);
    $names = fn(?string $search = null): array => array_column(inTenant($this->tenant, fn(): array => TenantUsers::options($search)), 'label');

    expect($names())->toBe(['Anna', 'Bert'])
        ->and($names('ann'))->toBe(['Anna']);
});
