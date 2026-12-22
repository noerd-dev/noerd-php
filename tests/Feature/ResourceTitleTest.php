<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Noerd\Data\RelationFieldDefinition;
use Noerd\Models\NoerdTenant;
use Noerd\Resources\ModelResource;
use Noerd\Resources\ResourceRegistry;
use Noerd\Services\RelationTitlesService;
use Noerd\Services\RequestStateService;
use Noerd\Tests\TestCase;
use Noerd\Traits\NoerdModel;

uses(TestCase::class, RefreshDatabase::class);

class ZzTitledThing extends Model
{
    use NoerdModel;

    protected $table = 'zz_titled_things';

    protected $guarded = [];
}

class ZzTitledThingResource extends ModelResource
{
    protected string|false|null $listYaml = 'zztitle::zz-titled-things-list';

    public static function model(): string
    {
        return ZzTitledThing::class;
    }
}

/**
 * @param  list<array<string, mixed>>  $columns
 */
function zzTitledList(array $columns): void
{
    writeScreenYaml('zztitle::zz-titled-things-list', ['columns' => $columns]);
    RequestStateService::forget('noerd.resource-titles');
}

function zzTitledThing(array $attributes): ZzTitledThing
{
    return inTenant(test()->tenant, fn(): ZzTitledThing => ZzTitledThing::query()->create($attributes));
}

beforeEach(function (): void {
    Schema::create('zz_titled_things', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('tenant_id');
        $table->string('number')->nullable();
        $table->string('name')->nullable();
        $table->date('issued_on')->nullable();
        $table->timestamps();
    });

    $this->tenant = NoerdTenant::factory()->create();
    app(ResourceRegistry::class)->register(ZzTitledThingResource::class, 'zz_titled_thing');
});

afterEach(function (): void {
    File::deleteDirectory(appConfigsPath('zztitle'));
    Schema::dropIfExists('zz_titled_things');
});

it('names a record by the first column of its list that holds a text', function (): void {
    zzTitledList([
        ['field' => 'issued_on', 'type' => 'date'],
        ['field' => 'number'],
        ['field' => 'name'],
    ]);

    expect(app(ZzTitledThingResource::class)->title(zzTitledThing(['number' => 'RE-1', 'name' => 'Ada', 'issued_on' => '2026-12-01'])))->toBe('RE-1');
});

it('names a record by the column marked recordTitle, also a hidden one', function (): void {
    zzTitledList([
        ['field' => 'number'],
        ['field' => 'name', 'show' => false, 'recordTitle' => true],
    ]);

    expect(app(ZzTitledThingResource::class)->title(zzTitledThing(['number' => 'RE-1', 'name' => 'Ada'])))->toBe('Ada');
});

it('falls back to the name, then the id, while the column is empty', function (): void {
    zzTitledList([['field' => 'number']]);

    expect(app(ZzTitledThingResource::class)->title(zzTitledThing(['name' => 'Ada'])))->toBe('Ada')
        ->and(app(ZzTitledThingResource::class)->title($thing = zzTitledThing([])))->toBe('#' . $thing->getKey());
});

it('names the record of a relation field like its resource, by the same column of a picked row', function (): void {
    zzTitledList([['field' => 'number']]);
    $definition = RelationFieldDefinition::model(listRoute: 'zz.titled.index', modelClass: ZzTitledThing::class);
    $relationTitlesService = app(RelationTitlesService::class);

    expect($relationTitlesService->title($definition, zzTitledThing(['number' => 'RE-7', 'name' => 'Ada'])))->toBe('RE-7')
        ->and($relationTitlesService->pickedTitleField($definition))->toBe('number');
});
