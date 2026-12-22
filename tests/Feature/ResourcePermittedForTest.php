<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Noerd\Enums\Profile;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Resources\Operation;
use Noerd\Resources\Resource;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceRegistry;
use Noerd\Tests\Support\SetupScreenLayouts;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, SetupScreenLayouts::class);

beforeEach(function (): void {
    $this->writeTenantScreens();
});

it('keeps the person and the screen rule out of reach of a resource', function (): void {
    expect((new ReflectionMethod(Resource::class, 'permittedFor'))->isFinal())->toBeTrue();
});

it('asks the screen rule before the object permission a resource overrides', function (): void {
    $user = NoerdUser::factory()->adminUser()->create();
    $administered = $user->tenants()->firstOrFail();
    $workedIn = NoerdTenant::factory()->create();
    $user->tenants()->attach($workedIn->id, ['profile_key' => Profile::User->value]);
    $tenants = app(ResourceRegistry::class)->get('noerd_tenant');

    expect($tenants->permittedFor(Operation::List, new ResourceContext($administered->id, user: $user)))->toBeTrue()
        ->and($tenants->permittedFor(Operation::List, new ResourceContext($workedIn->id, user: $user)))->toBeFalse()
        ->and($tenants->permittedFor(Operation::List, new ResourceContext($administered->id)))->toBeFalse();
});
