<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Noerd\Models\NoerdCollection;
use Noerd\Models\NoerdCollectionEntry;
use Noerd\Models\NoerdLanguage;
use Noerd\Models\NoerdUser;
use Noerd\Resources\Core\NoerdLanguageResource;
use Noerd\Services\ListCellRendererRegistryService;
use Noerd\Services\PicklistRegistryService;
use Noerd\Tests\Support\SetupScreenLayouts;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, SetupScreenLayouts::class);

/**
 * @param  array<string, mixed>  $column  further keys of the column `code`
 * @param  array<string, mixed>  $layout
 */
function zzLinkList(array $column = [], array $layout = []): void
{
    fakeScreenLayout('noerd::setup-languages-list', ['columns' => [['field' => 'name', 'label' => 'Name'], ['field' => 'code', 'label' => 'Code', ...$column]], ...$layout]);
}

/**
 * The cells of the column `code`, by their text.
 *
 * @param  array<string, mixed>  $query
 * @return array<string, array<string, mixed>>
 */
function zzCodeCells(array $query = []): array
{
    $rows = test()->get('/zz-link-languages?' . http_build_query($query))->assertOk()->inertiaProps('list.rows');

    return collect($rows)->mapWithKeys(fn(array $row): array => [$row['cells'][1]['text'] => $row['cells'][1]])->all();
}

beforeEach(function (): void {
    $this->writeLanguageScreens();
    Route::middleware('noerd')->group(fn() => Route::noerd('zz-link-languages', NoerdLanguageResource::class)->name('zz.link-languages'));
    Route::getRoutes()->refreshNameLookups();

    zzLinkList();
    $this->user = NoerdUser::factory()->adminUser()->create();
    $this->actingAs($this->user);
    NoerdLanguage::query()->delete();
    $this->german = NoerdLanguage::query()->create(['tenant_id' => $this->user->selected_tenant_id, 'code' => 'de', 'name' => 'Deutsch', 'is_active' => true, 'is_default' => true, 'sort_order' => 1]);
});

it('opens the record the arguments of a link cell name as a modal, reading them off the row', function (): void {
    zzLinkList(['type' => 'relationLink', 'route' => 'zz.link-languages.edit', 'arguments' => ['modelId' => '$id', 'origin' => 'cell']]);

    $cell = zzCodeCells()['de'];

    expect($cell['kind'])->toBe('relationLink')
        ->and($cell['link']['url'])->toBe(route('zz.link-languages.edit', ['modelId' => $this->german->id, 'origin' => 'cell'], absolute: false))
        ->and($cell['link']['modal'])->toBeTrue();
});

it('draws no link in a row without the related record', function (): void {
    zzLinkList(['type' => 'relationLink', 'route' => 'zz.link-languages.edit', 'arguments' => ['modelId' => '$zz_missing_id']]);

    expect(zzCodeCells()['de']['link'])->toBeNull();
});

it('hands a registered cell renderer the value and the text its type formats', function (): void {
    app(ListCellRendererRegistryService::class)->register('zzShout', 'zz::shout');
    zzLinkList(['cell' => 'zzShout']);

    $cell = zzCodeCells()['de'];

    expect($cell['renderer'])->toMatchArray(['key' => 'zz::shout', 'value' => 'de', 'text' => 'de'])
        ->and($cell['renderer']['row']['code'])->toBe('de');
});

it('draws a cell nobody registered a renderer for as its type says', function (): void {
    zzLinkList(['cell' => 'zzUnknown']);

    expect(zzCodeCells()['de'])->not->toHaveKey('renderer');
});

it('draws the rows as cards when the YAML asks for a grid, at most six beside each other', function (): void {
    $list = fn(): array => $this->get('/zz-link-languages')->assertOk()->inertiaProps('list');

    expect($list())->toMatchArray(['displayMode' => 'table', 'gridColumns' => 4]);

    zzLinkList(layout: ['displayMode' => 'grid', 'gridColumns' => 9]);

    expect($list())->toMatchArray(['displayMode' => 'grid', 'gridColumns' => 6]);
});

it('hands the color of the picked option to a badge cell', function (): void {
    zzLinkList(['type' => 'badge', 'options' => [['value' => 'de', 'label' => 'ZZ German', 'color' => 'yellow']]]);

    expect(zzCodeCells()['ZZ German'])->toMatchArray(['kind' => 'badge', 'color' => 'yellow']);
});

it('filters a badge column by the value of an option, in every spelling of the options', function (array $options): void {
    zzLinkList(['type' => 'badge', 'options' => $options]);
    NoerdLanguage::query()->create(['tenant_id' => $this->user->selected_tenant_id, 'code' => 'en', 'name' => 'English', 'is_active' => true, 'is_default' => false, 'sort_order' => 2]);

    $filter = $this->get('/zz-link-languages')->assertOk()->inertiaProps('list.columns.1.filter');

    expect($filter['options'])->toBe([['value' => 'de', 'label' => 'ZZ German'], ['value' => 'en', 'label' => 'ZZ English']])
        ->and(array_keys(zzCodeCells(['cf' => ['code' => $filter['options'][0]['value']]])))->toBe(['ZZ German']);
})->with([
    'a map' => [['de' => 'ZZ German', 'en' => 'ZZ English']],
    'rows' => [[['value' => 'de', 'label' => 'ZZ German'], ['value' => 'en', 'label' => 'ZZ English']]],
]);

it('names the choices of a badge and its column filter from a picklist or a setup collection', function (array $options): void {
    app(PicklistRegistryService::class)->register('zzCodes', fn(): array => ['de' => 'Zz German']);
    NoerdCollectionEntry::query()->create([
        'collection_id' => NoerdCollection::query()->create(['collection_key' => 'ZZ_CODES', 'name' => 'Zz'])->id,
        'data' => ['name' => 'Zz German', 'code' => 'de'],
    ]);
    zzLinkList(['type' => 'badge', 'options' => $options]);

    $list = $this->get('/zz-link-languages')->assertOk()->inertiaProps('list');

    expect($list['rows'][0]['cells'][1]['text'])->toBe('Zz German')
        ->and($list['columns'][1]['filter']['kind'])->toBe('options')
        ->and($list['columns'][1]['filter']['options'])->toBe([['value' => 'de', 'label' => 'Zz German']]);
})->with([
    'a picklist' => [['picklist' => 'zzCodes']],
    'a setup collection' => [['collection' => 'ZZ_CODES', 'label' => 'name', 'value' => 'code']],
]);
