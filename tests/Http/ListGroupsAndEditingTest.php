<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Noerd\Models\NoerdCollection;
use Noerd\Models\NoerdCollectionEntry;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceGateway;
use Noerd\Tests\Support\ScreenOnly\Resources\ZzScreenItemResource;
use Noerd\Tests\Support\ScreenOnly\ZzScreenItem;
use Noerd\Tests\Support\UsesScreenItems;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, UsesScreenItems::class);

/**
 * @param  array<string, mixed>  $list
 * @param  array<string, mixed>  $detail
 */
function zzItemScreens(array $list = [], array $detail = []): void
{
    test()->writeItemScreens([
        'columns' => [
            ['field' => 'title', 'label' => 'Title', 'editable' => true],
            ['field' => 'amount', 'label' => 'Amount', 'type' => 'number'],
            ['field' => 'status', 'label' => 'Status', 'show' => false, 'type' => 'badge', 'options' => [['value' => 'open', 'label' => 'Zz open']]],
            ['field' => 'sort', 'show' => false],
        ],
        ...$list,
    ], [
        'fields' => [
            ['field' => 'title', 'type' => 'text', 'required' => true],
            ['field' => 'sort', 'type' => 'number', 'show' => false],
        ],
        ...$detail,
    ]);
}

beforeEach(function (): void {
    actingAsNoerdUserForApp('ZZSCREEN');
    zzItemScreens();
    $this->routeItems();

    foreach ([['Pen', 'open', 3], ['Ink', null, 5], ['Cup', 'open', 4]] as [$title, $status, $amount]) {
        ZzScreenItem::create(['title' => $title, 'status' => $status, 'amount' => $amount]);
    }
});

describe('groups', function (): void {
    it('come first in the sorting and sum up all their rows, whatever the page shows', function (): void {
        zzItemScreens(['groupBy' => ['field' => 'status', 'direction' => 'desc', 'sum' => ['amount']], 'defaultSort' => ['field' => 'title', 'direction' => 'asc']]);

        $this->get('/zz-items?per_page=1')->assertInertia(fn(AssertableInertia $page) => $page
            ->where('list.rows.0.cells.0.text', 'Cup')
            ->where('list.rows.0.group', 'open')
            ->has('list.groups', 1)
            ->where('list.groups.0.label', 'Zz open')
            ->where('list.groups.0.count', 2)
            ->where('list.groups.0.summary.1.text', '7'));

        $this->get('/zz-items')->assertInertia(fn(AssertableInertia $page) => $page
            ->where('list.groups.1.label', __('Without assignment'))
            ->where('list.groups.1.count', 1)
            ->where('list.reorderUrl', null));
    });

    it('give every channel the same order', function (): void {
        zzItemScreens(['groupBy' => 'status']);

        $rows = app(ResourceGateway::class)->rows('zz_screen_item', ResourceContext::mcp(), ['sort' => 'title', 'direction' => 'asc']);

        expect(array_column($rows->items(), 'title'))->toBe(['Ink', 'Cup', 'Pen']);
    });
});

it('sorts by the defaultSort of the YAML on every channel while a call names none', function (): void {
    zzItemScreens(['defaultSort' => ['field' => 'title', 'direction' => 'asc']]);
    $titles = fn(array $input = []): array => array_column(app(ResourceGateway::class)->rows('zz_screen_item', ResourceContext::mcp(), $input)->items(), 'title');

    expect($titles())->toBe(['Cup', 'Ink', 'Pen'])
        ->and($titles(['sort' => 'title', 'direction' => 'desc']))->toBe(['Pen', 'Ink', 'Cup']);
});

describe('cells edited in the list', function (): void {
    it('offer the form field of the column and save it alone', function (): void {
        $item = ZzScreenItem::query()->where('title', 'Pen')->sole();

        $this->get('/zz-items')->assertInertia(fn(AssertableInertia $page) => $page
            ->where('list.columns.0.edit', ['kind' => 'text', 'options' => [], 'required' => true, 'step' => null])
            ->where('list.columns.1.edit', null)
            ->where('list.rows.2.updateUrl', "/zz-items/{$item->id}")
            ->where('list.rows.2.cells.0.value', 'Pen'));

        $this->put("/zz-items/{$item->id}", ['record' => ['title' => 'Pencil']], TestCase::FRAME_WRITE)->assertOk();
        $this->put("/zz-items/{$item->id}", ['record' => ['title' => '']], TestCase::FRAME_WRITE)->assertUnprocessable();

        expect($item->fresh()->only(['title', 'status', 'amount']))->toBe(['title' => 'Pencil', 'status' => 'open', 'amount' => 3]);
    });

    it('carry the version of their row, so one saved on an older version meets the conflict', function (): void {
        $item = ZzScreenItem::query()->where('title', 'Pen')->sole();
        $version = $this->get('/zz-items')->assertOk()->inertiaProps('list.rows.2.version');

        expect($version)->toBeString()->not->toBeEmpty();

        $this->travel(2)->seconds();
        $item->update(['status' => 'done']);

        $this->put("/zz-items/{$item->id}", ['record' => ['title' => 'Pencil'], 'version' => $version], TestCase::FRAME_WRITE)->assertConflict();
    });

    it('take the input of the form field: its type, its options and its step', function (array $field, ?array $edit): void {
        zzItemScreens(['columns' => [['field' => $field['field'], 'editable' => true]]], ['fields' => [$field]]);

        $offered = $this->get('/zz-items')->assertOk()->inertiaProps('list.columns.0.edit');

        expect($offered)->toEqual($edit === null ? null : ['options' => [], 'required' => false, 'step' => null, ...$edit]);
    })->with([
        'a number with a step' => [['field' => 'amount', 'type' => 'number', 'step' => 5], ['kind' => 'number', 'step' => '5']],
        'a number' => [['field' => 'amount', 'type' => 'number'], ['kind' => 'number', 'step' => 'any']],
        'an amount of money' => [['field' => 'amount', 'type' => 'currency'], ['kind' => 'number', 'step' => '0.01']],
        'a date' => [['field' => 'due_on', 'type' => 'date'], ['kind' => 'date']],
        'a checkbox' => [['field' => 'amount', 'type' => 'checkbox'], ['kind' => 'checkbox']],
        'a select' => [['field' => 'status', 'type' => 'select', 'options' => [['value' => 'open', 'label' => 'Zz open']]], ['kind' => 'select', 'options' => [['value' => 'open', 'label' => 'Zz open']]]],
        'a field too large for a cell' => [['field' => 'title', 'type' => 'richText'], null],
        'a field to read' => [['field' => 'title', 'type' => 'text', 'readOnly' => true], null],
    ]);

    it('are none where the form is locked', function (): void {
        zzItemScreens(detail: ['readOnly' => true]);

        $this->get('/zz-items')->assertInertia(fn(AssertableInertia $page) => $page->where('list.columns.0.edit', null));
    });

    it('are none for a person who may only read', function (): void {
        allowOnlyReading();

        $this->get('/zz-items')->assertInertia(fn(AssertableInertia $page) => $page
            ->where('list.columns.0.edit', null)
            ->where('list.rows.0.updateUrl', null));
    });
});

describe('rows sorted by hand', function (): void {
    beforeEach(function (): void {
        zzItemScreens(['reorder' => 'sort']);
        $this->ids = ZzScreenItem::query()->orderBy('id')->pluck('id')->map(strval(...))->all();
    });

    it('get their numbers and keep the new order', function (): void {
        $this->get('/zz-items')->assertInertia(fn(AssertableInertia $page) => $page->where('list.reorderUrl', '/zz-items/reorder'));

        [$pen, $ink, $cup] = $this->ids;
        $this->post('/zz-items/reorder', ['ids' => [$cup, $pen, $ink]], TestCase::FRAME_WRITE)->assertOk();

        expect(ZzScreenItem::query()->orderBy('sort')->pluck('title')->all())->toBe(['Cup', 'Pen', 'Ink']);

        // A page of two rows swaps their places and leaves the rest alone.
        $this->post('/zz-items/reorder', ['ids' => [$pen, $cup]], TestCase::FRAME_WRITE)->assertOk();

        expect(ZzScreenItem::query()->orderBy('sort')->pluck('title')->all())->toBe(['Pen', 'Cup', 'Ink']);
    });

    it('get numbers of their own where some share one or lack one', function (array $numbers): void {
        foreach ($this->ids as $position => $id) {
            ZzScreenItem::query()->whereKey($id)->update(['sort' => $numbers[$position]]);
        }

        [$pen, $ink, $cup] = $this->ids;
        $this->post('/zz-items/reorder', ['ids' => [$cup, $ink, $pen]], TestCase::FRAME_WRITE)->assertOk();

        expect(ZzScreenItem::query()->orderBy('sort')->pluck('sort', 'title')->all())->toBe(['Cup' => 1, 'Ink' => 2, 'Pen' => 3]);
    })->with(['the same number twice' => [[4, 4, 7]], 'one without a number' => [[null, 4, 7]]]);

    it('have no address in a list without `reorder:` or without the screen', function (): void {
        zzItemScreens();
        $this->post('/zz-items/reorder', ['ids' => $this->ids], TestCase::FRAME_WRITE)->assertNotFound();

        zzItemScreens(['reorder' => 'sort', 'channels' => ['mcp']]);
        $this->post('/zz-items/reorder', ['ids' => $this->ids], TestCase::FRAME_WRITE)->assertNotFound();
        $this->get('/zz-items')->assertNotFound();
    });

    it('stay as they are while the list is narrowed, for an unknown row and without the write permission', function (): void {
        $this->get('/zz-items?search=e')->assertInertia(fn(AssertableInertia $page) => $page->where('list.reorderUrl', null));
        $this->post('/zz-items/reorder', ['ids' => ['999']], TestCase::FRAME_WRITE)->assertUnprocessable();

        allowOnlyReading();

        $this->post('/zz-items/reorder', ['ids' => array_reverse($this->ids)], TestCase::FRAME_WRITE)->assertForbidden();
        expect(ZzScreenItem::query()->whereNotNull('sort')->exists())->toBeFalse();
    });
});

it('names a setup collection in the filter above the list, the headings of the groups and an editable cell', function (): void {
    NoerdCollectionEntry::query()->create([
        'collection_id' => NoerdCollection::query()->create(['collection_key' => 'ZZ_STATES', 'name' => 'Zz'])->id,
        'data' => ['name' => 'Zz from the collection', 'code' => 'open'],
    ]);
    $options = ['collection' => 'ZZ_STATES', 'label' => 'name', 'value' => 'code'];
    zzItemScreens([
        'columns' => [['field' => 'title'], ['field' => 'status', 'type' => 'badge', 'editable' => true, 'options' => $options]],
        'filters' => [['field' => 'status', 'label' => 'Status', 'options' => $options]],
        'groupBy' => 'status',
    ], ['fields' => [['field' => 'title', 'type' => 'text'], ['field' => 'status', 'type' => 'setupCollectionSelect', 'options' => $options]]]);
    $choices = [['value' => 'open', 'label' => 'Zz from the collection']];

    $list = $this->get('/zz-items?filter[status]=open')->assertOk()->inertiaProps('list');

    expect($list['header']['filters'][0]['options'])->toBe($choices)
        ->and($list['rows'])->toHaveCount(2)
        ->and($list['groups'][0]['label'])->toBe('Zz from the collection')
        ->and($list['columns'][1]['edit'])->toMatchArray(['kind' => 'select', 'options' => $choices]);
});

it('says which of its controls narrow the list', function (): void {
    zzItemScreens(['filters' => [['field' => 'status', 'label' => 'Status', 'options' => ['open' => 'Open']]], 'searchableColumns' => ['title']]);
    $header = fn(string $query): array => $this->get("/zz-items{$query}")->assertOk()->inertiaProps('list.header');

    expect($header(''))->toMatchArray(['hasFilters' => true, 'hasFilterRow' => true, 'hasClearAll' => false])
        ->and($header('?filter[status]=open')['hasClearAll'])->toBeFalse();

    zzItemScreens(['disableSearch' => true]);
    expect($header(''))->toMatchArray(['hasFilters' => false, 'hasFilterRow' => false, 'hasClearAll' => false]);
});

it('counts the records behind a tab and shows the answer of a lookup as a field of a saved record', function (): void {
    zzItemScreens(detail: [
        'tabs' => [
            ['number' => 1, 'label' => 'Zz item'],
            ['label' => 'Zz all', 'route' => 'zz.items.index', 'count' => ['resource' => 'zz_screen_item', 'filters' => []]],
        ],
        'fields' => [
            ['field' => 'title', 'type' => 'text'],
            ['type' => 'lookup', 'label' => 'Letters', 'lookup' => 'zz_item_title_length', 'arguments' => ['factor' => 2], 'valueType' => 'number'],
        ],
    ]);
    $form = '/zz-items/' . ZzScreenItem::query()->where('title', 'Pen')->value('id') . '/edit';

    expect(array_column($this->get($form)->assertOk()->inertiaProps('detail.form.tabs'), 'count', 'label'))->toBe(['Zz item' => null, 'Zz all' => '3'])
        ->and($this->elementProps($form, 'lookup'))->toBe([['value' => '6']])
        ->and($this->elementProps('/zz-items/create', 'lookup'))->toBe([['value' => null]]);
});

it('shows the text of `empty:` for a column without a value', function (): void {
    zzItemScreens(['columns' => [
        ['field' => 'title', 'label' => 'Title'],
        ['field' => 'status', 'label' => 'Status', 'empty' => 'Zz none'],
    ], 'defaultSort' => ['field' => 'title', 'direction' => 'asc']]);

    $this->get('/zz-items')->assertInertia(fn(AssertableInertia $page) => $page
        ->where('list.rows.0.cells.1.text', 'open')
        ->where('list.rows.1.cells.1.text', 'Zz none'));
});

it('opens the address a row carries, and nothing without one', function (): void {
    ZzScreenItem::query()->where('title', 'Pen')->update(['status' => '/zz/pen']);
    ZzScreenItem::query()->where('title', 'Cup')->update(['status' => 'https://evil.test']);
    zzItemScreens(['openRecord' => ['url' => '$status'], 'defaultSort' => ['field' => 'title', 'direction' => 'desc']]);

    $this->get('/zz-items')->assertInertia(fn(AssertableInertia $page) => $page
        ->where('list.rows.0.link.url', '/zz/pen')
        ->where('list.rows.1.link', null));
});

it('sends a hidden field along without drawing it', function (): void {
    $item = ZzScreenItem::query()->where('title', 'Pen')->sole();
    $item->update(['sort' => 7]);

    $this->get("/zz-items/{$item->id}/edit")->assertInertia(fn(AssertableInertia $page) => $page
        ->where('detail.record.sort', 7)
        ->where('detail.form.panels', fn($panels): bool => str_contains(json_encode($panels), '"title"') && ! str_contains(json_encode($panels), '"sort"')));
});

it('leaves out a tab whose route is not registered, and for a new record one of a saved record', function (): void {
    zzItemScreens(detail: ['tabs' => [
        ['number' => 1, 'label' => 'Item'],
        ['label' => 'Items', 'route' => 'zz.items.index', 'requiresId' => true],
        ['label' => 'Optional module', 'route' => 'zz.no-such-route'],
    ]]);
    $item = ZzScreenItem::query()->where('title', 'Pen')->sole();
    $labels = fn(string $url): array => array_column($this->get($url)->inertiaProps('detail.form.tabs'), 'label');

    expect($labels("/zz-items/{$item->id}/edit"))->toBe(['Item', 'Items'])
        ->and($labels('/zz-items/create'))->toBe(['Item']);
});

it('refuses a value beside the options of a select unless the select allows others', function (bool $allowOther): void {
    zzItemScreens(detail: ['fields' => [
        ['field' => 'title', 'type' => 'text'],
        ['field' => 'status', 'type' => 'select', 'allowOther' => $allowOther, 'options' => [['value' => 'open', 'label' => 'Open']]],
    ]]);

    $response = $this->postJson('/zz-items', ['record' => ['title' => 'Box', 'status' => 'lost']], TestCase::FRAME_WRITE);

    $allowOther ? $response->assertSuccessful() : $response->assertUnprocessable();
    expect(ZzScreenItem::query()->where('status', 'lost')->exists())->toBe($allowOther);
})->with(['others allowed' => true, 'only its options' => false]);

it('fills a null with the default of the YAML, never with one of the resource', function (): void {
    ZzScreenItemResource::$defaults = ['status' => 'planned', 'amount' => 9];
    zzItemScreens(detail: ['fields' => [
        ['field' => 'title', 'type' => 'text', 'default' => 'Nameless'],
        ['field' => 'status', 'type' => 'text'],
        ['field' => 'amount', 'type' => 'number'],
    ]]);

    $this->postJson('/zz-items', ['record' => ['title' => null, 'status' => null]], TestCase::FRAME_WRITE)->assertSuccessful();

    expect(ZzScreenItem::query()->where('title', 'Nameless')->sole())->status->toBeNull()->amount->toEqual(9);
});
