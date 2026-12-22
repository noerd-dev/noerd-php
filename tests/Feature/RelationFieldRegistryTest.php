<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Noerd\Data\RelationFieldDefinition;
use Noerd\Models\NoerdLanguage;
use Noerd\Models\NoerdUser;
use Noerd\Services\FieldTypeRegistryService;
use Noerd\Services\RelationFieldRegistryService;
use Noerd\Services\RelationTitlesService;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function zzPolymorphicRelations(FieldTypeRegistryService $fieldTypeRegistryService): RelationFieldRegistryService
{
    Route::get('zz-languages', fn() => '')->name('zz.languages.index');
    Route::get('zz-languages/{modelId}/edit', fn() => '')->name('zz.languages.edit');
    Route::getRoutes()->refreshNameLookups();

    $relationFieldRegistryService = new RelationFieldRegistryService($fieldTypeRegistryService);
    $relationFieldRegistryService->register('customerRelation', RelationFieldDefinition::model(listRoute: 'zz.customers.index', detailRoute: 'zz.customers.edit', modelClass: NoerdUser::class));
    $relationFieldRegistryService->register('setupLanguageRelation', RelationFieldDefinition::model(listRoute: 'zz.languages.index', detailRoute: 'zz.languages.edit', modelClass: NoerdLanguage::class));

    return $relationFieldRegistryService;
}

beforeEach(function (): void {
    Route::get('zz-customers', fn() => '')->name('zz.customers.index');
    Route::get('zz-customers/create', fn() => '')->name('zz.customers.create');
    Route::get('zz-customers/{modelId}/edit', fn() => '')->name('zz.customers.edit');
    Route::getRoutes()->refreshNameLookups();
});

it('registers a relation type as a field type drawn by the relation element', function (): void {
    $fieldTypeRegistryService = new FieldTypeRegistryService();
    $relationFieldRegistryService = new RelationFieldRegistryService($fieldTypeRegistryService);

    $relationFieldRegistryService->register('customerRelation', RelationFieldDefinition::model(
        listRoute: 'zz.customers.index',
        detailRoute: 'zz.customers.edit',
        modelClass: null,
        titleResolver: 'name',
    ));

    expect($relationFieldRegistryService->has('customerRelation'))->toBeTrue()
        ->and($relationFieldRegistryService->get('customerRelation')?->listRoute)->toBe('zz.customers.index')
        ->and($fieldTypeRegistryService->get('customerRelation')?->target)->toBe('noerd::relation-field')
        ->and($fieldTypeRegistryService->get('customerRelation')?->resolveProps(['field' => 'customer_id'], ['customer_id' => 12], 99))->toBe([
            'relation' => [
                'id' => 12,
                'title' => '',
                'record' => null,
                'recordFields' => [],
                'titleField' => 'name',
                'pickerUrl' => '/zz-customers?select=1',
                'detailUrl' => '/zz-customers/:id/edit',
                'createUrl' => '/zz-customers/create',
            ],
        ]);
});

it('names the records behind values filled into a form', function (): void {
    $relationFieldRegistryService = new RelationFieldRegistryService(new FieldTypeRegistryService());
    $relationFieldRegistryService->register('zzUserRelation', RelationFieldDefinition::model(listRoute: 'zz.customers.index', modelClass: NoerdUser::class, titleResolver: 'name'));
    $user = createNoerdUserForApp('ZZREL');
    $user->update(['name' => 'Zz Person']);
    $this->actingAs($user);

    $fields = [
        ['type' => 'block', 'fields' => [['field' => 'owner_id', 'type' => 'zzUserRelation']]],
        ['field' => 'empty_id', 'type' => 'zzUserRelation'],
        ['field' => 'name', 'type' => 'text'],
    ];

    expect($relationFieldRegistryService->named($fields, ['owner_id' => $user->id, 'empty_id' => null, 'name' => 'Zz']))
        ->toHaveKeys(['owner_id'])
        ->toHaveCount(1)
        ->and($relationFieldRegistryService->named($fields, ['owner_id' => $user->id])['owner_id'])->toMatchArray(['id' => $user->id, 'title' => 'Zz Person']);
});

it('draws a relation with the element a module names', function (): void {
    $fieldTypeRegistryService = new FieldTypeRegistryService();

    (new RelationFieldRegistryService($fieldTypeRegistryService))->register('customerAddressCardRelation', RelationFieldDefinition::model(
        listRoute: 'zz.customers.index',
        modelClass: null,
        titleResolver: 'label',
        element: 'customer::address-card',
    ));

    expect($fieldTypeRegistryService->get('customerAddressCardRelation')?->target)->toBe('customer::address-card');
});

it('narrows the list to pick from by fields of the record, and offers none while one is missing', function (): void {
    $fieldTypeRegistryService = new FieldTypeRegistryService();

    (new RelationFieldRegistryService($fieldTypeRegistryService))->register('addressRelation', RelationFieldDefinition::model(
        listRoute: 'zz.customers.index',
        detailRoute: 'zz.customers.edit',
        modelClass: null,
        scope: ['customer_id' => 'id'],
    ));

    $definition = $fieldTypeRegistryService->get('addressRelation');

    expect($definition?->resolveProps(['name' => 'address_id'], ['id' => 7], 7)['relation'])
        ->toMatchArray([
            'pickerUrl' => '/zz-customers?customer_id=7&select=1',
            'detailUrl' => '/zz-customers/:id/edit?customer_id=7',
            'createUrl' => '/zz-customers/create?customer_id=7',
        ])
        ->and($definition?->resolveProps(['name' => 'address_id'], [], null)['relation'])
        ->toMatchArray(['pickerUrl' => null, 'createUrl' => null]);
});

it('shows a translated title in the language of the session', function (): void {
    $definition = RelationFieldDefinition::model(
        listRoute: 'zz.customers.index',
        modelClass: null,
        titleResolver: fn(mixed $model): mixed => ['de' => 'Seite', 'en' => 'Page'],
    );

    session([NoerdLanguage::SESSION_KEY => 'en']);

    expect(app(RelationTitlesService::class)->title($definition, (object) []))->toBe('Page')
        ->and($definition->titleField)->toBeNull();
});

it('derives the relation type of a foreign-key column from the registered types', function (): void {
    $relationFieldRegistryService = new RelationFieldRegistryService(new FieldTypeRegistryService());

    $relationFieldRegistryService->register('fixtureWidgetRelation', RelationFieldDefinition::model(listRoute: 'zz.customers.index', modelClass: null));

    expect($relationFieldRegistryService->typeForColumn('fixture_widget_id'))->toBe('fixtureWidgetRelation')
        ->and($relationFieldRegistryService->typeForColumn('gadget_id'))->toBeNull()
        ->and($relationFieldRegistryService->typeForColumn('external_id'))->toBeNull()
        ->and($relationFieldRegistryService->typeForColumn('fixture_widget'))->toBeNull()
        ->and($relationFieldRegistryService->typeForColumn('name'))->toBeNull();
});

it('narrows the list to pick from by fixed filters and by fields of the record that may be empty', function (): void {
    $fieldTypeRegistryService = new FieldTypeRegistryService();

    (new RelationFieldRegistryService($fieldTypeRegistryService))->register('parentRelation', RelationFieldDefinition::model(
        listRoute: 'zz.customers.index',
        modelClass: null,
        filters: ['top_level' => 1, 'except_id' => '$id'],
    ));

    $definition = $fieldTypeRegistryService->get('parentRelation');

    expect($definition?->resolveProps(['name' => 'parent_id'], ['id' => 7], 7)['relation']['pickerUrl'])
        ->toBe('/zz-customers?top_level=1&except_id=7&select=1')
        ->and($definition?->resolveProps(['name' => 'parent_id'], [], null)['relation']['pickerUrl'])
        ->toBe('/zz-customers?top_level=1&select=1');
});

it('offers every registered type of a polymorphic relation and marks the stored one', function (): void {
    $fieldTypeRegistryService = new FieldTypeRegistryService();
    zzPolymorphicRelations($fieldTypeRegistryService)->registerPolymorphic('sourceRelation', ['customerRelation', 'setupLanguageRelation', 'zzUnknownRelation']);

    $props = $fieldTypeRegistryService->get('sourceRelation')?->resolveProps(['name' => 'source_id', 'typeField' => 'source_type'], ['source_type' => 'setupLanguageRelation', 'source_id' => null]);

    expect($fieldTypeRegistryService->get('sourceRelation')?->target)->toBe('noerd::polymorphic-relation-field')
        ->and($props['typeField'])->toBe('source_type')
        ->and($props['selected'])->toBe('setupLanguageRelation')
        ->and(array_keys($props['types']))->toBe(['customerRelation', 'setupLanguageRelation'])
        ->and($props['types']['customerRelation']['value'])->toBe('customerRelation')
        ->and($props['types']['setupLanguageRelation']['label'])->toBe('Setup Language')
        ->and($props['types']['setupLanguageRelation']['pickerUrl'])->toBe('/zz-languages?select=1')
        ->and($props['types']['setupLanguageRelation']['detailUrl'])->toBe('/zz-languages/:id/edit');
});

it('reads and writes the morph class of the model when the type column holds it', function (): void {
    $fieldTypeRegistryService = new FieldTypeRegistryService();
    zzPolymorphicRelations($fieldTypeRegistryService)->registerPolymorphic('sourceRelation', ['customerRelation', 'setupLanguageRelation'], storesModelClass: true);

    $props = $fieldTypeRegistryService->get('sourceRelation')?->resolveProps(['name' => 'source_id', 'typeField' => 'source_type'], ['source_type' => (new NoerdLanguage())->getMorphClass()]);

    expect($props['selected'])->toBe('setupLanguageRelation')
        ->and($props['types']['customerRelation']['value'])->toBe((new NoerdUser())->getMorphClass())
        ->and($props['types']['setupLanguageRelation']['value'])->toBe((new NoerdLanguage())->getMorphClass());
});

it('selects no type while the record names none', function (): void {
    $fieldTypeRegistryService = new FieldTypeRegistryService();
    zzPolymorphicRelations($fieldTypeRegistryService)->registerPolymorphic('sourceRelation', ['customerRelation'], storesModelClass: true);

    expect($fieldTypeRegistryService->get('sourceRelation')?->resolveProps(['name' => 'source_id', 'typeField' => 'source_type'], [])['selected'])->toBeNull();
});
