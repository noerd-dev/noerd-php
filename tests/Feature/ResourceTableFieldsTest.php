<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Noerd\Data\RelationFormDefinition;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\TenantHelper;
use Noerd\Lint\ResourceDefinitionLinter;
use Noerd\Resources\Definition\ResourceDefinition;
use Noerd\Resources\Definition\ResourceDefinitionLoader;
use Noerd\Resources\ModelResource;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceGateway;
use Noerd\Resources\ResourceRegistry;
use Noerd\Services\PicklistRegistryService;
use Noerd\Tests\Support\ResourceNamespace;
use Noerd\Tests\TestCase;
use Noerd\Traits\BelongsToTenant;

uses(TestCase::class, RefreshDatabase::class);

enum ZzTableState: string
{
    case Open = 'open';
    case Done = 'done';
}

class ZzTableOwner extends Model
{
    use BelongsToTenant;

    protected $table = 'zz_table_owners';

    protected $guarded = [];
}

class ZzTableThing extends Model
{
    use BelongsToTenant;
    use SoftDeletes;

    protected $table = 'zz_table_things';

    protected $guarded = ['id', 'uuid'];

    protected $hidden = ['secret'];

    protected $attributes = ['priority' => 3];

    protected $casts = ['state' => ZzTableState::class, 'settings' => 'array', 'custom_attributes' => 'array'];

    public function owner(): BelongsTo
    {
        return $this->belongsTo(ZzTableOwner::class, 'owner_id');
    }
}

class ZzTableOwnerResource extends ModelResource
{
    protected string|false|null $listYaml = 'zztable::zz-table-owners-list';

    public static function model(): string
    {
        return ZzTableOwner::class;
    }
}

class ZzTableQuietOwnerResource extends ZzTableOwnerResource
{
    public function currentValue(Model $record, string $field): mixed
    {
        return $field === 'name' ? null : parent::currentValue($record, $field);
    }
}

class ZzTableKey extends Model
{
    use BelongsToTenant;

    protected $table = 'zz_table_keys';

    protected $guarded = [];
}

class ZzTableKeyResource extends ModelResource
{
    protected string|false|null $listYaml = 'zztable::zz-table-keys-list';

    public static function model(): string
    {
        return ZzTableKey::class;
    }
}

class ZzTableThingResource extends ModelResource
{
    protected string|false|null $listYaml = 'zztable::zz-table-things-list';

    public static function model(): string
    {
        return ZzTableThing::class;
    }
}

class ZzTableThingDeclaringResource extends ZzTableThingResource
{
    protected function relatedColumns(): array
    {
        return ['owner' => ['name']];
    }
}

class ZzTableThingFormResource extends ZzTableThingResource
{
    public function relationForms(): array
    {
        return ['owner' => RelationFormDefinition::make('owner')];
    }
}

/**
 * @param  array<string, mixed>  $definition
 */
function zzDefineTableKey(array $definition = []): void
{
    app(ResourceRegistry::class)->register(ZzTableKeyResource::class, 'zz_table_key', ['plural' => 'zz_table_keys', 'label' => 'key', ...$definition]);
}

/**
 * @param  class-string<ZzTableOwnerResource>  $resource
 */
function zzDefineTableOwner(string $resource = ZzTableOwnerResource::class): void
{
    app(ResourceRegistry::class)->register($resource, 'zz_table_owner', ['plural' => 'zz_table_owners', 'label' => 'owner']);
}

/**
 * @param  array<string, mixed>  $definition
 * @param  class-string<ZzTableThingResource>  $resource
 */
function zzDefineTableThing(array $definition = [], string $resource = ZzTableThingResource::class): void
{
    zzDefineTableOwner();
    app(ResourceRegistry::class)->register($resource, 'zz_table_thing', ['plural' => 'zz_table_things', 'label' => 'thing', ...$definition]);
}

/**
 * A call with the fields of a form, by name and type, and the columns of a list.
 *
 * @param  array<string, string>  $fields
 * @param  list<string>|null  $columns
 */
function zzTableContext(array $fields = [], ?array $columns = null, string $channel = ResourceContext::API): ResourceContext
{
    return new ResourceContext(
        TenantHelper::requireTenantId(),
        $channel,
        layout: $fields === [] ? null : ['fields' => array_map(fn(string $name, string $type): array => ['field' => $name, 'type' => $type], array_keys($fields), $fields)],
        user: NoerdAuth::user(),
        list: $columns === null ? null : ['columns' => array_map(fn(string $name): array => ['field' => $name], $columns)],
    );
}

/**
 * @param  array<string, array<string, mixed>>  $resources
 * @return Collection<int, array<string, mixed>>
 */
function zzTableIssues(array $resources): Collection
{
    return collect((new ResourceDefinitionLinter(ResourceNamespace::directory($resources), app(PicklistRegistryService::class)))->lint())
        ->filter(fn(array $issue): bool => str_contains($issue['file'], basename(ResourceNamespace::root())))
        ->values();
}

/**
 * @return array<string, array<string, mixed>>
 */
function zzTableSpecs(string $key = 'zz_table_thing'): array
{
    return app(ResourceRegistry::class)->get($key)->definition()->fieldSpecs();
}

beforeEach(function (): void {
    actingAsNoerdUserForApp('ZZTABLE');
    $this->gateway = app(ResourceGateway::class);

    foreach (['owners', 'keys', 'things'] as $list) {
        writeScreenYaml("zztable::zz-table-{$list}-list");
    }

    Schema::create('zz_table_owners', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('tenant_id');
        $table->string('name', 80);
        $table->timestamps();
    });

    Schema::create('zz_table_things', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('tenant_id');
        $table->char('uuid', 36)->nullable();
        $table->string('title', 120);
        $table->char('code', 2)->nullable();
        $table->text('note')->nullable();
        $table->decimal('amount', 8, 2)->nullable();
        $table->boolean('done')->default(false);
        $table->integer('priority');
        $table->integer('rank')->default(7);
        $table->date('due_on')->nullable();
        $table->string('state')->nullable();
        $table->json('settings')->nullable();
        $table->string('secret')->nullable();
        $table->string('internal')->nullable();
        $table->foreignId('owner_id')->nullable()->constrained('zz_table_owners');
        $table->json('custom_attributes')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });
});

afterEach(function (): void {
    File::deleteDirectory(appConfigsPath('zztable'));
    Schema::dropIfExists('zz_table_things');
    Schema::dropIfExists('zz_table_owners');
});

describe('the fields of a table', function (): void {
    it('are its columns, typed by the schema and the casts of the model', function (): void {
        zzDefineTableThing();

        $specs = zzTableSpecs();

        expect($specs['title'])->toMatchArray(['type' => 'string', 'required' => true])
            ->and($specs['code'])->toMatchArray(['type' => 'string', 'nullable' => true])
            ->and($specs['note']['type'])->toBe('string')
            ->and($specs['amount']['type'])->toBe('number')
            ->and($specs['done'])->toMatchArray(['type' => 'boolean', 'omittable' => true])
            ->and($specs['due_on']['type'])->toBe('date')
            ->and($specs['state'])->toMatchArray(['type' => 'enum', 'values' => ['open', 'done']])
            ->and($specs['settings']['type'])->toBe('map')
            ->and($specs['owner_id'])->toMatchArray(['type' => 'reference', 'resource' => 'zz_table_owner', 'nullable' => true])
            ->and($specs['created_at'])->toBe(['type' => 'datetime', 'readOnly' => true, 'sortable' => true]);
    });

    it('never hold the key, the tenant, the trash, the custom attributes or a hidden attribute', function (): void {
        zzDefineTableThing(['internal' => ['internal']]);

        expect(array_keys(zzTableSpecs()))->toContain('title')
            ->not->toContain('id', 'tenant_id', 'deleted_at', 'custom_attributes', 'secret', 'internal');
    });

    it('are read-only while the model guards them, unless the class writes them on create', function (): void {
        zzDefineTableThing();

        expect(zzTableSpecs()['uuid'])->toMatchArray(['type' => 'string', 'readOnly' => true])->not->toHaveKey('required');

        zzDefineTableThing(['createOnly' => ['uuid'], 'readOnly' => ['amount'], 'filterable' => ['owner_id']]);

        expect(zzTableSpecs()['uuid'])->toMatchArray(['createOnly' => true])->not->toHaveKey('readOnly')
            ->and(zzTableSpecs()['amount'])->toMatchArray(['readOnly' => true])
            ->and(zzTableSpecs()['owner_id'])->toMatchArray(['filterable' => true]);
    });

    it('are required only while neither the table nor the model has a default for them', function (): void {
        zzDefineTableThing();

        expect(zzTableSpecs()['title'])->toMatchArray(['required' => true])
            ->and(zzTableSpecs()['priority'])->toMatchArray(['omittable' => true])->not->toHaveKeys(['required', 'nullable'])
            ->and(zzTableSpecs()['rank'])->toMatchArray(['omittable' => true])->not->toHaveKeys(['required', 'nullable']);
    });

    it('take their default for an empty value on create and refuse it on update', function (): void {
        zzDefineTableThing(['channels' => ['api']]);
        $context = zzTableContext(['title' => 'text', 'priority' => 'number', 'rank' => 'number']);

        $thing = ZzTableThing::query()->findOrFail($this->gateway->create('zz_table_thing', $context, ['title' => 'First', 'priority' => '', 'rank' => ''])->getKey());

        expect($thing->rank)->toBe(7)
            ->and($thing->priority)->toBe(3)
            ->and(fn() => $this->gateway->update('zz_table_thing', $context, $thing->id, ['rank' => '']))->toThrow(ValidationException::class);

        $this->gateway->update('zz_table_thing', $context, $thing->id, ['rank' => 9]);

        expect($thing->refresh()->rank)->toBe(9);
    });

    it('are searched in every text column and sorted by every plain one, unless the class says otherwise', function (): void {
        zzDefineTableThing();
        $resource = app(ResourceRegistry::class)->get('zz_table_thing');

        expect($resource->defaultSearchColumns())->toBe(['uuid', 'title', 'code', 'note', 'state', 'internal'])
            ->and($resource->sortColumns())->toContain('title', 'amount', 'created_at')
            ->not->toContain('note', 'settings');

        zzDefineTableThing(['sort' => ['title'], 'internal' => ['internal']]);
        $resource = app(ResourceRegistry::class)->get('zz_table_thing');

        expect($resource->sortColumns())->toBe(['title'])
            ->and($resource->defaultSearchColumns())->toBe(['uuid', 'title', 'code', 'note', 'state']);
    });

    it('are none while the table does not exist and are read once it does', function (): void {
        Schema::drop('zz_table_things');
        zzDefineTableThing();

        expect(zzTableSpecs())->toBe([]);

        Schema::create('zz_table_things', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->string('title');
        });

        expect(array_keys(zzTableSpecs()))->toBe(['title']);
    });

    it('count only while the class declares none', function (): void {
        $read = fn(array $contract = []): ResourceDefinition => ResourceDefinitionLoader::fromArray('zz_table_thing', ['plural' => 'zz_table_things', 'label' => 'thing', ...$contract], 'zz', ZzTableThingResource::class);

        expect($read()->derivesFields())->toBeTrue()
            ->and($read(['fields' => false])->derivesFields())->toBeFalse()
            ->and($read(['fields' => false])->fieldSpecs())->toBe([])
            ->and(array_keys($read(['fields' => ['title' => ['type' => 'string']]])->fieldSpecs()))->toBe(['title']);
    });

    it('are what a call writes and reads, without the ones no channel may see', function (): void {
        zzDefineTableThing(['channels' => ['api'], 'internal' => ['internal']]);
        $context = zzTableContext(['title' => 'text', 'state' => 'text', 'owner_id' => 'number', 'uuid' => 'text', 'internal' => 'text', 'secret' => 'text', 'owner.name' => 'text']);
        $owner = ZzTableOwner::create(['name' => 'Ada']);

        $thing = $this->gateway->create('zz_table_thing', $context, [
            'title' => 'First',
            'state' => 'open',
            'owner_id' => $owner->id,
        ]);

        foreach (['uuid', 'internal', 'secret'] as $closed) {
            expect(fn() => $this->gateway->create('zz_table_thing', $context, ['title' => 'Second', $closed => 'forged']))->toThrow(ValidationException::class);
        }

        expect($thing->tenant_id)->toBe(TenantHelper::requireTenantId())
            ->and($thing->title)->toBe('First')
            ->and($thing->uuid)->toBeNull()
            ->and($thing->internal)->toBeNull()
            ->and($thing->secret)->toBeNull()
            ->and($this->gateway->read('zz_table_thing', $context, $thing->id))
            ->toMatchArray(['id' => $thing->id, 'title' => 'First', 'state' => 'open', 'owner_id' => $owner->id, 'owner' => ['name' => 'Ada']])
            ->not->toHaveKeys(['internal', 'secret', 'tenant_id']);
    });
});

describe('a field no channel writes', function (): void {
    it('is every field of a type that offers neither create nor update', function (array $definition): void {
        zzDefineTableThing(['operations' => ['list', 'get', 'delete'], ...$definition]);

        $specs = zzTableSpecs();

        expect($specs)->not->toBe([])
            ->and(array_filter($specs, fn(array $spec): bool => ($spec['readOnly'] ?? false) !== true))->toBe([])
            ->and(array_filter($specs, fn(array $spec): bool => isset($spec['createOnly'])))->toBe([]);
    })->with([
        'read off the table' => [['createOnly' => ['uuid']]],
        'declared' => [['fields' => ['title' => ['type' => 'string', 'required' => true], 'uuid' => ['type' => 'string', 'createOnly' => true]]]],
    ]);

    it('is a timestamp of the model, also where the class declares the fields', function (): void {
        zzDefineTableThing(['channels' => ['api'], 'fields' => [
            'title' => ['type' => 'string', 'required' => true],
            'priority' => ['type' => 'integer'],
            'created_at' => ['type' => 'datetime'],
            'updated_at' => ['type' => 'datetime'],
        ]]);
        $context = zzTableContext(['title' => 'text', 'priority' => 'number', 'created_at' => 'datetime']);

        $thing = $this->gateway->create('zz_table_thing', $context, ['title' => 'First', 'priority' => 1]);

        expect(array_keys(array_filter(zzTableSpecs(), fn(array $spec): bool => $spec['readOnly'] ?? false)))->toBe(['created_at', 'updated_at'])
            ->and($thing->title)->toBe('First')
            ->and(fn() => $this->gateway->create('zz_table_thing', $context, ['title' => 'Second', 'created_at' => '2001-01-01 00:00:00']))->toThrow(ValidationException::class);
    });
});

describe('a column that looks like a secret', function (): void {
    beforeEach(function (): void {
        Schema::create('zz_table_keys', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->string('title');
            $table->string('api_token')->nullable();
            $table->timestamps();
        });
        $this->key = ZzTableKey::create(['title' => 'Mail', 'api_token' => 'tok-1']);
        $this->context = zzTableContext(['title' => 'text', 'api_token' => 'text'], ['title', 'api_token'], ResourceContext::SCREEN);
    });

    afterEach(function (): void {
        Schema::dropIfExists('zz_table_keys');
    });

    it('is written but never read, searched or filtered by', function (): void {
        zzDefineTableKey();
        $count = fn(array $input): int => count($this->gateway->rows('zz_table_key', $this->context, $input)->items());

        expect(zzTableSpecs('zz_table_key')['api_token'])->toMatchArray(['writeOnly' => true])
            ->and($this->gateway->read('zz_table_key', $this->context, $this->key->id)['api_token'])->toBeNull()
            ->and($count(['search' => 'tok']))->toBe(0)
            ->and($count(['column_filters' => ['api_token' => 'nothing']]))->toBe(1);
    });

    it('keeps its stored value when an empty one is sent, and takes a new one', function (): void {
        zzDefineTableKey();

        $this->gateway->update('zz_table_key', $this->context, $this->key->id, ['title' => 'Mail', 'api_token' => '']);
        expect($this->key->refresh()->api_token)->toBe('tok-1');

        $this->gateway->update('zz_table_key', $this->context, $this->key->id, ['api_token' => 'tok-2']);
        expect($this->key->refresh()->api_token)->toBe('tok-2');
    });

    it('is read while the class lists it under readOnly', function (): void {
        zzDefineTableKey(['readOnly' => ['api_token']]);

        expect($this->gateway->read('zz_table_key', $this->context, $this->key->id)['api_token'])->toBe('tok-1');
    });

    it('is a lint error until the class decides', function (array $decision, array $severities): void {
        $issues = zzTableIssues(['ZzTableKeyResource' => ['extends' => ZzTableKeyResource::class, 'list' => 'zztable::keys-list', 'contract' => $decision]]);

        expect($issues->pluck('severity')->all())->toBe($severities);
    })->with([
        'undecided' => [[], ['error']],
        'write-only' => [['writeOnly' => ['api_token']], []],
        'internal' => [['internal' => ['api_token']], []],
        'readable' => [['readOnly' => ['api_token']], []],
    ]);
});

describe('a column of a related record', function (): void {
    beforeEach(function (): void {
        $this->owner = ZzTableOwner::create(['name' => 'Ada']);
        $this->thing = ZzTableThing::create(['title' => 'First', 'priority' => 1, 'owner_id' => $this->owner->id]);
        ZzTableThing::create(['title' => 'Second', 'priority' => 1]);
        $this->rows = fn(array $columns, array $input = [], array $list = []): array => $this->gateway->rows('zz_table_thing', ResourceContext::screenList([
            'columns' => array_map(fn(string $field): array => ['field' => $field], $columns),
            ...$list,
        ]), ['sort' => 'title', ...$input])->items();
    });

    it('is named by its Eloquent relation and typed by the related type', function (): void {
        zzDefineTableThing();
        $resource = app(ResourceRegistry::class)->get('zz_table_thing');

        expect($resource->relationColumnOf('owner.name'))->toBe(['owner', 'name'])
            ->and($resource->relationField('owner.name')?->type())->toBe('string')
            ->and($resource->relationField('owner.id')?->type())->toBe('integer')
            ->and($resource->relationColumnOf('owner.tenant_id'))->toBeNull()
            ->and($resource->relationColumnOf('owner_record.name'))->toBeNull()
            ->and($resource->relationColumnOf('title.length'))->toBeNull()
            ->and($resource->relationColumnOf('custom_attributes.name'))->toBeNull();
    });

    it('is declared by its relation, never named in the contract', function (): void {
        zzDefineTableThing();
        $resource = app(ResourceRegistry::class)->get('zz_table_thing');
        $declared = $this->gateway->declaredPaths('zz_table_thing', ResourceContext::screen());

        expect(ResourceGateway::declares($declared, 'owner.name', $resource))->toBeTrue()
            ->and(ResourceGateway::declares($declared, 'owner.name'))->toBeFalse()
            ->and(ResourceGateway::declares($declared, 'owner.secret', $resource))->toBeFalse();
    });

    it('is answered, searched and filtered by where the list shows it', function (): void {
        zzDefineTableThing();

        $found = ($this->rows)(['title', 'owner.name'], ['search' => 'Ada']);

        expect($found)->toHaveCount(1)
            ->and($found[0])->toMatchArray(['title' => 'First', 'owner' => ['name' => 'Ada']])
            ->and(($this->rows)(['title', 'owner.name'], ['search' => 'Ada'], ['searchableColumns' => ['title']]))->toBe([])
            ->and(array_column(($this->rows)(['title', 'owner.name'], ['column_filters' => ['owner.name' => 'Ada']]), 'title'))->toBe(['First'])
            ->and(($this->rows)(['title'], ['column_filters' => ['owner.name' => 'Ada']]))->toHaveCount(2);
    });

    it('answers nothing of a related type the person may not read and does not filter by it', function (): void {
        zzDefineTableThing();
        Gate::define(AccessHelper::OBJECT_READ_GATE, fn($user, string $model): bool => $model !== ZzTableOwner::class);

        expect(array_map(fn(array $row): mixed => data_get($row, 'owner.name'), ($this->rows)(['title', 'owner.name'])))->toBe([null, null])
            ->and(($this->rows)(['title', 'owner.name'], ['column_filters' => ['owner.name' => 'Ada']]))->toHaveCount(2);
    });

    it('is read the way its own type reads it', function (): void {
        zzDefineTableThing();
        zzDefineTableOwner(ZzTableQuietOwnerResource::class);

        expect(($this->rows)(['title', 'owner.name'])[0]['owner'])->toBe(['name' => null]);
    });

    it('needs a declaration of the class while no resource owns the related model', function (string $resource, ?string $name): void {
        app(ResourceRegistry::class)->register($resource, 'zz_table_thing', ['plural' => 'zz_table_things', 'label' => 'thing']);

        expect(data_get(($this->rows)(['title', 'owner.name'])[0], 'owner.name'))->toBe($name);
    })->with([
        'undeclared' => [ZzTableThingResource::class, null],
        'declared' => [ZzTableThingDeclaringResource::class, 'Ada'],
    ]);

    it('is refused to a caller who names it beside the columns of the list', function (): void {
        zzDefineTableThing(['channels' => ['api']]);

        $this->gateway->rows('zz_table_thing', zzTableContext(columns: ['title']), ['sort' => 'title'], ['title', 'owner.name']);
    })->throws(ValidationException::class, 'Unknown name: owner.name.');

    it('is read with the form that shows it and written while the resource saves the related record', function (): void {
        zzDefineTableThing(['channels' => ['api']], ZzTableThingFormResource::class);
        $context = zzTableContext(['title' => 'text', 'owner.name' => 'text']);

        expect($this->gateway->read('zz_table_thing', $context, $this->thing->id)['owner'])->toBe(['name' => 'Ada']);

        $this->gateway->update('zz_table_thing', $context, $this->thing->id, ['owner' => ['name' => 'Grace']]);

        expect($this->owner->refresh()->name)->toBe('Grace');
    });

    it('is read-only without a relation form of the resource or where the form locks it', function (string $resource, array $field): void {
        zzDefineTableThing(['channels' => ['api']], $resource);
        $context = new ResourceContext(TenantHelper::requireTenantId(), ResourceContext::API, layout: ['fields' => [['field' => 'owner.name', 'type' => 'text', ...$field]]], user: NoerdAuth::user());

        expect(fn() => $this->gateway->update('zz_table_thing', $context, $this->thing->id, ['owner' => ['name' => 'Grace']]))->toThrow(ValidationException::class)
            ->and($this->owner->refresh()->name)->toBe('Ada');
    })->with([
        'no relation form' => [ZzTableThingResource::class, []],
        'a read-only field' => [ZzTableThingFormResource::class, ['readOnly' => true]],
    ]);
});

describe('noerd:lint', function (): void {
    it('names a flagged column the table does not have', function (): void {
        $issues = zzTableIssues(['ZzTableThingResource' => ['extends' => ZzTableThingResource::class, 'list' => 'zztable::things-list', 'contract' => [
            'internal' => ['gone_elsewhere'],
            'readOnly' => ['amount', 'no_column'],
        ]]]);

        expect($issues->pluck('location')->all())->toBe(['readOnly.no_column']);
    });

    it('warns of a readOnly flag on a field no channel writes anyway', function (): void {
        $issues = zzTableIssues([
            'ZzTableThingResource' => ['extends' => ZzTableThingResource::class, 'list' => 'zztable::things-list', 'contract' => [
                'operations' => ['list', 'get'],
                'readOnly' => ['amount', 'secret'],
            ]],
            'ZzTableOwnerResource' => ['extends' => ZzTableOwnerResource::class, 'list' => 'zztable::owners-list', 'contract' => [
                'fields' => [
                    'name' => ['type' => 'string', 'readOnly' => true],
                    'created_at' => ['type' => 'datetime', 'readOnly' => true],
                ],
            ]],
        ]);

        expect($issues->pluck('severity', 'location')->all())->toEqual(['readOnly.amount' => 'warning', 'fields.created_at' => 'warning']);
    });
});
