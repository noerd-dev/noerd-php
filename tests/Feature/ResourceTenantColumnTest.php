<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\SchemaColumnCache;
use Noerd\Lint\TenantLinter;
use Noerd\Models\NoerdTenant;
use Noerd\Resources\Definition\InvalidResourceDefinitionException;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Resources\ModelResource;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceGateway;
use Noerd\Resources\ResourceRegistry;
use Noerd\Tests\Support\ResourceNamespace;
use Noerd\Tests\TestCase;
use Noerd\Traits\BelongsToTenant;

uses(TestCase::class, RefreshDatabase::class);

class ZzTenantColumnThing extends Model
{
    use BelongsToTenant;

    protected $table = 'zz_tenant_column_things';

    protected $guarded = [];
}

class ZzUnscopedThing extends Model
{
    protected $table = 'zz_tenant_column_things';

    protected $guarded = [];
}

class ZzTenantColumnThingResource extends ModelResource
{
    protected string|false|null $listYaml = 'zztencol::zz-tenant-column-things-list';

    public static function model(): string
    {
        return ZzTenantColumnThing::class;
    }
}

class ZzUnscopedThingResource extends ZzTenantColumnThingResource
{
    public static function model(): string
    {
        return ZzUnscopedThing::class;
    }
}

/**
 * @return list<array{file: string, location: string, severity: string, message: string}>
 */
function zzTenantIssues(): array
{
    return array_values(array_filter(
        app(TenantLinter::class)->lint(),
        fn(array $issue): bool => str_contains($issue['message'], 'zz_tenant_column_thing'),
    ));
}

/**
 * @param  string|null  $column  null: records shared between the tenants
 * @param  class-string<ZzTenantColumnThingResource>  $resource
 */
function zzRegisterTenantColumnThing(?string $column = 'tenant_id', string $resource = ZzTenantColumnThingResource::class): void
{
    app(ResourceRegistry::class)->register($resource, 'zz_tenant_column_thing', [
        'plural' => 'zz_tenant_column_things',
        'label' => 'thing',
        'tenantColumn' => $column,
        'fields' => [
            'title' => ['type' => 'string', 'required' => true],
            'tenant_id' => ['type' => 'integer', 'nullable' => true],
        ],
    ]);
}

/**
 * @param  list<string>  $tenantColumns  the integer columns next to the title
 */
function zzTenantColumnTable(array $tenantColumns): void
{
    Schema::create('zz_tenant_column_things', function (Blueprint $table) use ($tenantColumns): void {
        $table->id();
        $table->string('title');

        foreach ($tenantColumns as $column) {
            $table->unsignedBigInteger($column)->nullable();
        }

        $table->timestamps();
    });

    SchemaColumnCache::clear();
}

function zzTenantColumnContext(?int $tenantId = null): ResourceContext
{
    return new ResourceContext($tenantId ?? (int) test()->tenantId, ResourceContext::SCREEN, layout: ['fields' => [['field' => 'title', 'type' => 'text']]], user: NoerdAuth::user());
}

/**
 * @return list<string>
 */
function zzTenantColumnTitles(): array
{
    return collect(app(ResourceGateway::class)->list('zz_tenant_column_thing', zzTenantColumnContext())->items())
        ->map(fn(Model $record): string => $record->title)
        ->sort()
        ->values()
        ->all();
}

beforeEach(function (): void {
    $user = actingAsNoerdUserForApp('ZZTENCOL');
    $this->tenantId = (int) $user->selected_tenant_id;

    writeScreenYaml('zztencol::zz-tenant-column-things-list');
    zzRegisterTenantColumnThing();
});

afterEach(function (): void {
    File::deleteDirectory(appConfigsPath('zztencol'));
    Schema::dropIfExists('zz_tenant_column_things');
    SchemaColumnCache::clear();
});

it('narrows and stamps by the tenant, with one tenant as with several', function (bool $multiple): void {
    config(['noerd.tenants.enabled' => $multiple]);
    zzTenantColumnTable(['tenant_id']);
    $other = NoerdTenant::factory()->create();
    inTenant($other, fn() => ZzTenantColumnThing::query()->create(['title' => 'Foreign']));

    $created = app(ResourceGateway::class)->create('zz_tenant_column_thing', zzTenantColumnContext(), ['title' => 'Mine', 'tenant_id' => $other->id]);

    expect((int) $created->tenant_id)->toBe($this->tenantId)
        ->and(zzTenantColumnTitles())->toBe(['Mine'])
        ->and(zzTenantIssues())->toBe([]);
})->with(['several tenants' => true, 'one tenant' => false]);

it('refuses a model without the tenant trait, at the call and in the lint, also with one tenant', function (): void {
    config(['noerd.tenants.enabled' => false]);
    zzTenantColumnTable(['tenant_id']);
    zzRegisterTenantColumnThing(resource: ZzUnscopedThingResource::class);

    $issues = zzTenantIssues();

    expect(fn() => zzTenantColumnTitles())->toThrow(LogicException::class, 'NoerdModel')
        ->and($issues)->toHaveCount(1)
        ->and($issues[0]['severity'])->toBe('error')
        ->and($issues[0]['message'])->toContain('zz_tenant_column_thing');

    $this->artisan('noerd:lint')->expectsOutputToContain('tenant_id')->assertFailed();
});

it('reports a table without the column a model of a tenant needs', function (): void {
    zzTenantColumnTable([]);

    expect(zzTenantIssues())->toHaveCount(1)
        ->and(zzTenantIssues()[0]['message'])->toContain('zz_tenant_column_things');
});

it('shares the records between the tenants when the resource says so', function (): void {
    zzTenantColumnTable([]);
    zzRegisterTenantColumnThing(null, ZzUnscopedThingResource::class);
    ZzUnscopedThing::query()->create(['title' => 'Existing']);

    app(ResourceGateway::class)->create('zz_tenant_column_thing', zzTenantColumnContext(), ['title' => 'New']);

    expect(zzTenantColumnTitles())->toBe(['Existing', 'New'])
        ->and(zzTenantIssues())->toBe([]);
});

it('reports a model of no resource whose table names a tenant', function (): void {
    zzTenantColumnTable(['tenant_id']);
    app(ResourceRegistry::class)->forget('zz_tenant_column_thing');
    $namespace = Str::beforeLast(ResourceNamespace::of([]), '\\');
    $models = ResourceNamespace::root() . '/' . $namespace . '/Models';
    File::ensureDirectoryExists($models);
    File::put($models . '/ZzLooseThing.php', "<?php\n\nnamespace {$namespace}\\Models;\n\nclass ZzLooseThing extends \\ZzUnscopedThing {}\n");
    ResourceNamespace::load($namespace . '\\Models\\', $models);
    $directory = new ResourceDirectory();
    $directory->addNamespace($namespace . '\\Resources');

    $issues = array_values(array_filter(
        (new TenantLinter(app(ResourceRegistry::class), $directory))->lint(),
        fn(array $issue): bool => str_contains($issue['message'], 'zz_tenant_column_things'),
    ));

    expect($issues)->toHaveCount(1)
        ->and($issues[0]['message'])->toContain('NoerdModel');
});

it('refuses another name for the tenant column', function (): void {
    zzRegisterTenantColumnThing('company_id');
})->throws(InvalidResourceDefinitionException::class, 'tenantColumn');
