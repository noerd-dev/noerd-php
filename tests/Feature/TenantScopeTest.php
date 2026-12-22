<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Noerd\Enums\Profile;
use Noerd\Exceptions\MissingTenantContextException;
use Noerd\Models\NoerdCollection;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->own, $this->other] = NoerdTenant::factory()->count(2)->create();
    $this->mine = NoerdCollection::factory()->create(['tenant_id' => $this->own->id, 'name' => 'Zz A']);
    $this->foreign = NoerdCollection::factory()->create(['tenant_id' => $this->other->id, 'name' => 'Zz B']);
});

it('reads only the records of the selected tenant', function (): void {
    $user = NoerdUser::factory()->create();
    $this->own->addMember($user, Profile::User->value);
    $this->actingAs($user);

    expect(NoerdCollection::query()->pluck('id'))->toContain($this->mine->id)->not->toContain($this->foreign->id);
});

it('reads nothing for a signed-in person without a tenant', function (): void {
    $this->actingAs(NoerdUser::factory()->create());

    expect(NoerdCollection::query()->count())->toBe(0);
});

it('refuses a query without a person or a tenant context, unless it reads across the tenants', function (): void {
    expect(fn() => NoerdCollection::query()->pluck('id'))->toThrow(MissingTenantContextException::class)
        ->and(NoerdCollection::query()->acrossTenants()->pluck('id'))->toContain($this->mine->id)->toContain($this->foreign->id);
});

it('keeps a condition added with orWhere inside the tenant the query names', function (): void {
    $query = fn() => NoerdCollection::query()->ofTenant($this->own->id)->where('name', 'Zz A')->orWhere('name', 'Zz B');

    expect($query()->pluck('id')->all())->toBe([$this->mine->id])
        ->and($query()->update(['name' => 'Zz C']))->toBe(1)
        ->and($this->foreign->newQuery()->acrossTenants()->whereKey($this->foreign->id)->value('name'))->toBe('Zz B');
});
