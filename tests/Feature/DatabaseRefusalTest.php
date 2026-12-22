<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\SchemaColumnCache;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdTenant;
use Noerd\Resources\ModelResource;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceGateway;
use Noerd\Resources\ResourceRefusedException;
use Noerd\Resources\ResourceRegistry;
use Noerd\Tests\TestCase;
use Noerd\Traits\NoerdModel;

uses(TestCase::class, RefreshDatabase::class);

class ZzUniqueShelf extends Model
{
    use NoerdModel;

    protected $table = 'zz_unique_shelves';

    protected $guarded = [];
}

class ZzUniqueShelfResource extends ModelResource
{
    /** @var (Closure(array<string, mixed>): Model)|null */
    public static ?Closure $creates = null;

    protected string|false|null $listYaml = 'zzunique::zz-unique-shelves-list';

    protected string|false|null $detailYaml = 'zzunique::zz-unique-shelf-detail';

    public static function model(): string
    {
        return ZzUniqueShelf::class;
    }

    public function performCreate(array $data): Model
    {
        return self::$creates === null ? parent::performCreate($data) : (self::$creates)($data);
    }
}

/**
 * @param  list<string>  $fields
 */
function zzShelfForm(array $fields): void
{
    writeScreenYaml('zzunique::zz-unique-shelf-detail', [
        'fields' => array_map(fn(string $field): array => ['field' => $field, 'type' => 'text', 'label' => ucfirst($field)], $fields),
    ], 'detail');
    StaticConfigHelper::flushRuntimeCaches();
}

/**
 * @return array<string, list<string>>
 */
function zzShelfErrors(Closure $write): array
{
    try {
        $write();
    } catch (ValidationException $exception) {
        return $exception->errors();
    }

    return [];
}

beforeEach(function (): void {
    Schema::create('zz_unique_shelves', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('tenant_id');
        $table->string('code')->nullable();
        $table->string('hall')->nullable();
        $table->string('place')->nullable();
        $table->foreignId('parent_id')->nullable()->constrained('zz_unique_shelves')->restrictOnDelete();
        $table->timestamps();
        $table->unique(['tenant_id', 'code']);
        $table->unique(['hall', 'place']);
    });
    $this->reopenTransaction();
    SchemaColumnCache::clear();

    writeScreenYaml('zzunique::zz-unique-shelves-list', ['columns' => [['field' => 'code']]]);
    zzShelfForm(['code', 'hall', 'place', 'parent_id']);
    actingAsNoerdUserForApp('ZZUNIQUE');
    app(ResourceRegistry::class)->register(ZzUniqueShelfResource::class, 'zz_unique_shelf', ['plural' => 'zz_unique_shelves', 'label' => 'shelf', 'channels' => ['api', 'mcp']]);

    $this->gateway = app(ResourceGateway::class);
    $this->context = new ResourceContext(TenantHelper::requireTenantId(), ResourceContext::API, user: NoerdAuth::user());
    $this->create = fn(array $data): Model => $this->gateway->create('zz_unique_shelf', $this->context, $data);
});

afterEach(function (): void {
    ZzUniqueShelfResource::$creates = null;
    DB::table('zz_unique_shelves')->update(['parent_id' => null]);
    Schema::dropIfExists('zz_unique_shelves');
    File::deleteDirectory(appConfigsPath('zzunique'));
    SchemaColumnCache::clear();
    StaticConfigHelper::flushRuntimeCaches();
});

it('names the fields of a value that exists already, on create and on update', function (): void {
    ($this->create)(['code' => 'A', 'hall' => 'North', 'place' => '1']);
    $other = ($this->create)(['code' => 'B', 'hall' => 'North', 'place' => '2']);

    expect(zzShelfErrors(fn() => ($this->create)(['code' => 'A'])))->toBe(['code' => [__('validation.unique', ['attribute' => 'Code'])]])
        ->and(array_keys(zzShelfErrors(fn() => $this->gateway->update('zz_unique_shelf', $this->context, $other->id, ['place' => '1']))))->toBe(['hall', 'place'])
        ->and($other->fresh()->place)->toBe('2')
        ->and(ZzUniqueShelf::query()->count())->toBe(2);
});

it('lets another tenant use the value', function (): void {
    inTenant(NoerdTenant::factory()->create(), fn(): ZzUniqueShelf => ZzUniqueShelf::create(['code' => 'A']));

    expect(($this->create)(['code' => 'A'])->code)->toBe('A');
});

it('leaves a resource that adopts the existing record alone', function (): void {
    ZzUniqueShelfResource::$creates = fn(array $data): Model => ZzUniqueShelf::query()->updateOrCreate(['code' => $data['code']], $data);
    $first = ($this->create)(['code' => 'A', 'hall' => 'North']);

    expect(($this->create)(['code' => 'A', 'hall' => 'South'])->id)->toBe($first->id)
        ->and($first->fresh()->hall)->toBe('South');
});

it('refuses and reports a value the form does not show', function (): void {
    Exceptions::fake();
    zzShelfForm(['hall']);
    ZzUniqueShelfResource::$creates = fn(array $data): Model => ZzUniqueShelf::create([...$data, 'code' => 'generated']);
    ($this->create)(['hall' => 'North']);

    expect(fn() => ($this->create)(['hall' => 'South']))->toThrow(ResourceRefusedException::class);
    Exceptions::assertReported(UniqueConstraintViolationException::class);
});

it('names the field of a record that does not exist', function (): void {
    expect(array_keys(zzShelfErrors(fn() => ($this->create)(['code' => 'A', 'parent_id' => 999]))))->toBe(['parent_id'])
        ->and(ZzUniqueShelf::query()->exists())->toBeFalse();
});

it('refuses to delete a record others still use', function (): void {
    $parent = ($this->create)(['code' => 'A']);
    ($this->create)(['code' => 'B', 'parent_id' => $parent->id]);

    expect(fn() => $this->gateway->delete('zz_unique_shelf', $this->context, $parent->id))
        ->toThrow(ResourceRefusedException::class, 'Other records still use this entry')
        ->and($parent->fresh())->not->toBeNull();
});

it('keeps an error of another table an error', function (): void {
    ZzUniqueShelfResource::$creates = function (array $data): Model {
        DB::table('noerd_tenants')->insert(['id' => TenantHelper::requireTenantId(), 'name' => 'Twice', 'uuid' => 'x']);

        return ZzUniqueShelf::create($data);
    };

    expect(fn() => ($this->create)(['code' => 'A']))->toThrow(QueryException::class);
});
