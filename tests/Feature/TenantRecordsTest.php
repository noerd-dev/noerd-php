<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Noerd\Data\RelationFormDefinition;
use Noerd\Exceptions\MissingTenantContextException;
use Noerd\Layout\RelationFormSync;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Resources\Resource;
use Noerd\Resources\ResourceRegistry;
use Noerd\Resources\TenantRecords;
use Noerd\Tests\TestCase;
use Noerd\Traits\BelongsToTenant;

uses(TestCase::class, RefreshDatabase::class);

class ZzTenantRecord extends Model
{
    use BelongsToTenant;

    protected $table = 'zz_tenant_records';

    protected $guarded = [];
}

class ZzTenantRecordChild extends ZzTenantRecord {}

class ZzScopedRecord extends Model
{
    use BelongsToTenant;

    protected $table = 'zz_tenant_records';

    protected $guarded = [];
}

class ZzPlainRecord extends Model
{
    protected $table = 'zz_tenant_records';
}

class ZzTenantRecordResource extends Resource
{
    public static function model(): string
    {
        return ZzTenantRecord::class;
    }

    public function relationForms(): array
    {
        return ['zzForm' => RelationFormDefinition::make('zzRelation', ['title'])];
    }

    public function performCreate(array $data): Model
    {
        return ZzTenantRecord::create($data);
    }
}

class ZzTenantRecordGuestResource extends ZzTenantRecordResource
{
    public static function ownsModel(): bool
    {
        return false;
    }
}

function zzRegisterTenantRecord(string $key = 'zz_tenant_record', bool $owns = true): void
{
    app(ResourceRegistry::class)->register($owns ? ZzTenantRecordResource::class : ZzTenantRecordGuestResource::class, $key, [
        'plural' => $key . 's',
        'label' => 'record',
        'fields' => ['title' => ['type' => 'string']],
    ]);
}

beforeEach(function (): void {
    Schema::create('zz_tenant_records', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('tenant_id');
        $table->string('title');
        $table->timestamps();
    });

    $this->reopenTransaction();

    zzRegisterTenantRecord();
    [$this->tenant, $this->other] = NoerdTenant::factory()->count(2)->create();
});

afterEach(fn() => Schema::dropIfExists('zz_tenant_records'));

it('finds the resource of a model and of its subclass', function (): void {
    $resourceRegistry = app(ResourceRegistry::class);

    expect($resourceRegistry->forModel(ZzTenantRecord::class)?->key())->toBe('zz_tenant_record')
        ->and($resourceRegistry->forModel(ZzTenantRecordChild::class)?->key())->toBe('zz_tenant_record')
        ->and($resourceRegistry->forModel(ZzPlainRecord::class))->toBeNull();
});

it('refuses two resources that both claim one model', function (): void {
    zzRegisterTenantRecord('zz_tenant_record_other');

    app(ResourceRegistry::class)->forModel(ZzTenantRecord::class);
})->throws(InvalidArgumentException::class, 'all claim');

it('takes the resource that claims the model when several are registered', function (): void {
    zzRegisterTenantRecord(owns: false);
    zzRegisterTenantRecord('zz_tenant_record_other');

    expect(app(ResourceRegistry::class)->forModel(ZzTenantRecord::class)?->key())->toBe('zz_tenant_record_other');
});

it('finds only the records of the tenant of the call', function (): void {
    $own = inTenant($this->tenant, fn() => ZzTenantRecord::create(['title' => 'Own']));
    $foreign = inTenant($this->other, fn() => ZzTenantRecord::create(['title' => 'Foreign']));
    $find = fn(string $modelClass, int|string $id): ?Model => inTenant($this->tenant, fn(): ?Model => app(TenantRecords::class)->find($modelClass, $id));

    expect($find(ZzTenantRecord::class, $own->id)?->title)->toBe('Own')
        ->and($find(ZzTenantRecord::class, $foreign->id))->toBeNull()
        ->and($find(ZzTenantRecord::class, '1 or 1'))->toBeNull()
        ->and($find(ZzTenantRecordChild::class, (string) $own->id))->toBeInstanceOf(ZzTenantRecordChild::class);
});

it('reads a model without a resource through its own tenant scope', function (): void {
    inTenant($this->tenant, fn() => ZzScopedRecord::create(['title' => 'Own']));
    inTenant($this->other, fn() => ZzScopedRecord::create(['title' => 'Foreign']));

    expect(inTenant($this->tenant, fn(): array => app(TenantRecords::class)->query(ZzScopedRecord::class)->pluck('title')->all()))->toBe(['Own']);
});

it('refuses a model that has neither a resource nor a tenant', function (): void {
    inTenant($this->tenant, fn() => app(TenantRecords::class)->query(ZzPlainRecord::class));
})->throws(LogicException::class, 'Register a resource');

it('refuses to read without a tenant', function (): void {
    app(TenantRecords::class)->query(ZzTenantRecord::class);
})->throws(MissingTenantContextException::class);

it('takes the relation forms from the resource', function (): void {
    expect(array_keys(RelationFormSync::forms(ZzTenantRecord::class)))->toBe(['zzForm'])
        ->and(RelationFormSync::forms(ZzPlainRecord::class))->toBe([]);
});

it('scopes a model by its tenant and leaves one without a tenant alone', function (): void {
    inTenant($this->tenant, fn() => ZzTenantRecord::create(['title' => 'Own']));
    inTenant($this->other, fn() => ZzTenantRecord::create(['title' => 'Foreign']));
    $titles = fn(string $modelClass): array => inTenant($this->tenant, fn(): array => app(TenantRecords::class)->scopedQuery($modelClass)->pluck('title')->all());

    expect($titles(ZzTenantRecord::class))->toBe(['Own'])
        ->and($titles(ZzPlainRecord::class))->toBe(['Own', 'Foreign']);
});

it('names only the tenants a person may work in, and every one for a super admin', function (): void {
    $user = NoerdUser::factory()->create();
    $this->tenant->addMember($user, null);
    $named = fn(): array => inTenant($this->tenant, fn(): array => app(TenantRecords::class)->relatedQuery(NoerdTenant::class)->whereKey([$this->tenant->id, $this->other->id])->pluck('id')->all());

    expect($named())->toBe([$this->tenant->id]);

    $this->actingAs($user);
    expect($named())->toBe([$this->tenant->id]);

    $this->actingAs(NoerdUser::factory()->superAdmin()->create());
    expect($named())->toBe([$this->tenant->id, $this->other->id]);
});
