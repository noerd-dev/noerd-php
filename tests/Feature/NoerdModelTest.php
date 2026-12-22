<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Noerd\Database\Factories\NoerdSettingsFactory;
use Noerd\Exceptions\DeletionBlockedException;
use Noerd\Models\NoerdSettings;
use Noerd\Models\NoerdTenant;
use Noerd\Services\TenantDeletionService;
use Noerd\Tests\TestCase;
use Noerd\Traits\NoerdModel;

uses(TestCase::class, RefreshDatabase::class);

class ZzNoerdModelThing extends Model
{
    use NoerdModel;

    protected $table = 'zz_noerd_model_things';

    protected $guarded = [];
}

class ZzNoerdModelKept extends ZzNoerdModelThing
{
    public function deletionBlocker(): ?string
    {
        return __('Zz keeps it.');
    }
}

class ZzNoerdModelCasting extends ZzNoerdModelThing
{
    protected function casts(): array
    {
        return ['custom_attributes' => 'collection'];
    }
}

beforeEach(function (): void {
    Schema::create('zz_noerd_model_things', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('tenant_id');
        $table->json('custom_attributes')->nullable();
        $table->timestamps();
    });
});

afterEach(fn() => Schema::dropIfExists('zz_noerd_model_things'));

it('belongs to the tenant of the context', function (): void {
    $own = NoerdTenant::factory()->create();
    $other = NoerdTenant::factory()->create();
    inTenant($other, fn() => ZzNoerdModelThing::query()->create());

    $created = inTenant($own, fn() => ZzNoerdModelThing::query()->create());

    expect((int) $created->tenant_id)->toBe($own->id)
        ->and(inTenant($own, fn(): int => ZzNoerdModelThing::query()->count()))->toBe(1)
        ->and(ZzNoerdModelThing::query()->acrossTenants()->count())->toBe(2);
});

it('reads the custom attributes as an array, unless the model casts them itself', function (): void {
    $tenant = NoerdTenant::factory()->create();
    $thing = inTenant($tenant, fn() => ZzNoerdModelThing::query()->create(['custom_attributes' => ['sap' => '42']]));

    expect($thing->fresh()->custom_attributes)->toBe(['sap' => '42'])
        ->and(ZzNoerdModelCasting::query()->ofTenant($tenant->id)->first()->custom_attributes)->toBeInstanceOf(Collection::class);
});

it('finds the factory next to the model', function (): void {
    expect(NoerdSettings::factory())->toBeInstanceOf(NoerdSettingsFactory::class);
});

it('refuses every delete of a record its model keeps, but not the deletion of its tenant', function (): void {
    $tenant = NoerdTenant::factory()->create();
    $kept = inTenant($tenant, fn() => ZzNoerdModelKept::query()->create());

    expect(fn() => inTenant($tenant, fn() => $kept->delete()))->toThrow(DeletionBlockedException::class, 'Zz keeps it.')
        ->and(ZzNoerdModelThing::query()->ofTenant($tenant->id)->count())->toBe(1);

    app(TenantDeletionService::class)->delete($tenant);

    expect(NoerdTenant::query()->whereKey($tenant->id)->exists())->toBeFalse();
});

it('deletes a record its model does not keep', function (): void {
    $tenant = NoerdTenant::factory()->create();
    $thing = inTenant($tenant, fn() => ZzNoerdModelThing::query()->create());

    inTenant($tenant, fn() => $thing->delete());

    expect(ZzNoerdModelThing::query()->ofTenant($tenant->id)->count())->toBe(0);
});
