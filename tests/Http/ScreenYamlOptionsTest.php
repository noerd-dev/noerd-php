<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Noerd\Exceptions\StepNotOfferedException;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\TenantHelper;
use Noerd\Layout\ListCellFormatter;
use Noerd\Resources\ResourceAction;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceGateway;
use Noerd\Services\PicklistRegistryService;
use Noerd\Tests\Support\ScreenOnly\ZzScreenItem;
use Noerd\Tests\Support\UsesScreenItems;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, UsesScreenItems::class);

/**
 * @return array<string, mixed>
 */
function zzOptionList(array $list, array $detail = []): array
{
    test()->writeItemScreens($list, $detail);

    return json_decode((string) json_encode(test()->get('/zz-items')->assertOk()->inertiaProps('list')), true);
}

/**
 * @return array<string, mixed>
 */
function zzOptionDetail(array $detail, string $path = '/zz-items/create'): array
{
    test()->writeItemScreens(detail: $detail);

    return json_decode((string) json_encode(test()->get($path)->assertOk()->inertiaProps('detail')), true);
}

/**
 * The presented fields by name, however deep they stand.
 *
 * @param  array<mixed>  $node
 * @return array<string, array<string, mixed>>
 */
function zzOptionFields(array $node): array
{
    $fields = is_string($node['name'] ?? null) && ($node['kind'] ?? null) === 'field' ? [$node['name'] => $node] : [];

    foreach ($node as $child) {
        $fields += is_array($child) ? zzOptionFields($child) : [];
    }

    return $fields;
}

beforeEach(function (): void {
    $this->user = actingAsNoerdUserForApp('ZZSCREEN');
    $this->writeItemScreens();
    $this->routeItems();
    $this->item = ZzScreenItem::create(['title' => 'Pen', 'amount' => 3, 'due_on' => '2026-01-31']);
});

describe('a list', function (): void {
    it('shows its description and the numbers of its lines when asked to', function (): void {
        expect(zzOptionList(['description' => 'What we sell', 'showLineNumbers' => true]))->toMatchArray(['description' => 'What we sell', 'showLineNumbers' => true])
            ->and(zzOptionList([]))->toMatchArray(['description' => null, 'showLineNumbers' => false]);
    });

    it('draws a column without a type by its database column, numbers to the right', function (): void {
        $list = zzOptionList(['columns' => [
            ['field' => 'title'],
            ['field' => 'amount'],
            ['field' => 'due_on'],
            ['field' => 'zz_parent_id', 'type' => 'number', 'align' => 'left'],
            ['field' => 'status', 'align' => 'center'],
        ]]);

        expect(array_column($list['columns'], 'align'))->toBe(['left', 'right', 'left', 'left', 'center'])
            ->and($list['rows'][0]['cells'][2]['text'])->not->toBe('2026-01-31');
    });

    it('draws every cell in the kind of its column', function (): void {
        $this->item->forceFill(['status' => 'open', 'amount' => 1])->save();

        $cells = zzOptionList(['columns' => [
            ['field' => 'status', 'type' => 'badge', 'options' => [['value' => 'open', 'label' => 'Open', 'color' => 'green']]],
            ['field' => 'amount', 'type' => 'bool'],
            ['field' => 'due_on', 'type' => 'date'],
            ['field' => 'title', 'type' => 'text'],
        ]])['rows'][0]['cells'];

        expect(array_column($cells, 'kind'))->toBe(['badge', 'bool', 'date', 'text'])
            ->and($cells[0]['text'])->toBe('Open')
            ->and($cells[1]['truthy'])->toBeTrue()
            ->and($cells[3]['text'])->toBe('Pen');
    });

    it('takes the text of a plain list of options as their value', function (): void {
        ZzScreenItem::create(['title' => 'Cup', 'status' => 'done']);
        $this->item->forceFill(['status' => 'open'])->save();
        $layout = [
            'filters' => [['field' => 'status', 'label' => 'Status', 'options' => ['open', 'done']]],
            'columns' => [['field' => 'title'], ['field' => 'status', 'type' => 'badge', 'options' => ['open', 'done']]],
        ];

        $list = zzOptionList($layout);
        $titles = fn(string $query): array => array_map(fn(array $row): string => $row['cells'][0]['text'], $this->get("/zz-items?{$query}")->assertOk()->inertiaProps('list.rows'));

        expect(array_column($list['columns'][1]['filter']['options'], 'value'))->toBe(['open', 'done'])
            ->and(array_column($list['header']['filters'][0]['options'], 'value'))->toBe(['open', 'done'])
            ->and($titles('filter[status]=done'))->toBe(['Cup'])
            ->and($titles('cf[status]=open'))->toBe(['Pen']);
    });

    it('shares the width by `width:` and leaves out a hidden column', function (): void {
        $columns = zzOptionList(['columns' => [['field' => 'title', 'width' => 3], ['field' => 'status', 'width' => 1], ['field' => 'amount', 'show' => false]]])['columns'];

        expect(array_column($columns, 'field'))->toBe(['title', 'status'])
            ->and(array_column($columns, 'widthPercent'))->toEqual([75, 25]);
    });

    it('draws a header button with its icon, style and shortcut', function (): void {
        $header = zzOptionList(['actions' => [
            ['label' => 'New', 'route' => 'zz.items.create', 'icon' => 'plus', 'shortcut' => 'x'],
            ['label' => 'Other', 'route' => 'zz.items.index', 'in' => 'page', 'style' => 'secondary'],
        ]])['header'];
        $buttons = collect([...array_filter([$header['primary']]), ...$header['secondary']])->flatMap(fn(array $entry): array => array_is_list($entry) ? $entry : [$entry])->keyBy('label');

        expect($buttons['New'])->toMatchArray(['icon' => 'plus', 'secondary' => false])
            ->and(mb_strtolower((string) json_encode($buttons['New']['shortcut'])))->toContain('"x"')
            ->and($buttons['Other'])->toMatchArray(['icon' => null, 'secondary' => true, 'shortcut' => null]);
    });

    it('draws a bulk action with its icon and style', function (): void {
        $actions = zzOptionList(['bulkActions' => [
            ['label' => 'Plan', 'route' => 'zz.items.create', 'icon' => 'calendar', 'style' => 'danger'],
            ['label' => 'Copy', 'route' => 'zz.items.create', 'style' => 'primary'],
            ['label' => 'Odd', 'route' => 'zz.items.create', 'style' => 'glitter'],
        ]])['bulkActions'];

        expect(array_column($actions, 'variant'))->toBe(['danger', 'primary', 'secondary'])
            ->and(array_column($actions, 'icon'))->toBe(['calendar', null, null]);
    });

    it('opens a dialog of the row menu above the list', function (): void {
        $menu = zzOptionList(['columns' => [['field' => 'title'], ['field' => 'action', 'actions' => [
            ['label' => 'Archive', 'dialog' => 'archive_zz_item'],
        ]]]])['rows'][0]['cells'][1]['actions'];

        expect($menu)->toHaveCount(1)
            ->and($menu[0])->toMatchArray(['label' => 'Archive', 'url' => null, 'link' => [
                'url' => route('zz.items.dialog', ['modelId' => $this->item->id, 'dialog' => 'archive_zz_item'], absolute: false), 'modal' => true, 'newTab' => false,
            ]]);
    });

    it('offers a lookup in the row menu and the header, and only one that exists', function (): void {
        $list = zzOptionList([
            'actions' => [['label' => 'Count', 'lookup' => 'zz_open_item_count'], ['label' => 'Nothing', 'lookup' => 'zz_unknown']],
            'columns' => [['field' => 'title'], ['field' => 'action', 'actions' => [
                ['label' => 'Length', 'lookup' => 'zz_item_title_length', 'icon' => 'ruler'],
                ['label' => 'Nothing', 'lookup' => 'zz_unknown'],
            ]]],
        ]);

        expect(json_encode($list['rows'][0]))->toContain(json_encode("/zz-items/{$this->item->id}/lookups/zz_item_title_length"))->toContain('"icon":"ruler"')->not->toContain('Nothing')
            ->and(json_encode($list['header']))->toContain(json_encode('/zz-items/lookups/zz_open_item_count'))->not->toContain('Nothing');
    });

    it('keeps the button that opens a form for a person who may only create', function (): void {
        Gate::define(AccessHelper::OBJECT_WRITE_GATE, fn(): bool => false);
        $header = zzOptionList(['actions' => [
            ['label' => 'Create', 'route' => 'zz.items.create'],
            ['label' => 'Manage', 'route' => 'zz.items.index', 'in' => 'page'],
        ]])['header'];

        expect((string) json_encode([$header['primary'], $header['secondary']]))->toContain('"Create"')->not->toContain('"Manage"');
    });

    it('leaves out the buttons of a person who may only read', function (): void {
        allowOnlyReading();
        $list = zzOptionList([
            'enableBulkDelete' => true,
            'actions' => [['label' => 'New', 'route' => 'zz.items.create']],
            'bulkActions' => [['label' => 'Plan', 'route' => 'zz.items.create']],
        ]);

        expect($list['bulkActions'])->toBe([])
            ->and($list['header']['primary'])->toBeEmpty();
    });

    it('is empty for a person who may not read the records', function (): void {
        Gate::define(AccessHelper::OBJECT_READ_GATE, fn(): bool => false);

        expect(zzOptionList(['actions' => [['label' => 'New', 'route' => 'zz.items.create']]]))->toMatchArray(['rows' => []]);
    });
});

describe('a form', function (): void {
    it('leaves out a button to a new record for a person who may not create one', function (): void {
        $labels = fn(): array => array_column(zzOptionDetail(['actions' => [
            ['label' => 'Next', 'route' => 'zz.items.create'],
            ['label' => 'All', 'route' => 'zz.items.index'],
        ]], "/zz-items/{$this->item->id}/edit")['page']['actions'], 'label');

        expect($labels())->toBe(['Next', 'All']);

        allowOnlyReading();

        expect($labels())->toBe(['All']);
    });

    it('draws a field with its help, placeholder, step and highlight', function (): void {
        $fields = zzOptionFields(zzOptionDetail(['fields' => [
            ['field' => 'title', 'type' => 'text', 'helpText' => 'As printed', 'placeholder' => 'A name', 'highlight' => true],
            ['field' => 'amount', 'type' => 'number', 'step' => 0.5],
        ]]));

        expect($fields['title']['context'])->toMatchArray(['helpText' => 'As printed', 'highlighted' => true])
            ->and($fields['title']['field'])->toMatchArray(['placeholder' => 'A name', 'resolved' => ['step' => null]])
            ->and($fields['amount']['context'])->toMatchArray(['helpText' => null, 'highlighted' => false])
            ->and($fields['amount']['field']['resolved']['step'])->toBe('0.5');
    });

    it('lays its fields out in the columns of `cols:`, a block in its own', function (): void {
        $panel = fn(array $detail): array => zzOptionDetail($detail)['form']['panels'][0]['block'];
        $block = ['type' => 'block', 'title' => 'More', 'fields' => [['field' => 'status', 'type' => 'text']]];

        expect($panel([])['cols'])->toBe('12')
            ->and($panel(['cols' => 6])['cols'])->toBe('6')
            ->and((string) json_encode($panel(['cols' => 6, 'fields' => [[...$block, 'cols' => 4]]])))->toContain('"cols":"4"');
    });

    it('names the save button by `saveLabel:`, with variants by the state of the form', function (mixed $saveLabel, ?string $label, ?array $variants): void {
        expect(Arr::only(zzOptionDetail(['saveLabel' => $saveLabel])['page'], ['saveLabel', 'saveLabels']))->toBe(['saveLabel' => $label, 'saveLabels' => $variants]);
    })->with([
        'no label' => [null, null, null],
        'one label' => ['Publish', 'Publish', null],
        'variants, an empty one left out' => [
            [['label' => 'Send', 'showIf' => 'status'], ['label' => 'Keep'], ['label' => '']],
            'Keep',
            [['label' => 'Send', 'show' => [['path' => 'status', 'value' => null, 'negate' => false]]], ['label' => 'Keep', 'show' => null]],
        ],
    ]);

    it('fills the options of a choice from the picklist its `options:` name, asked in the tenant', function (): void {
        $askedTenantId = null;
        app(PicklistRegistryService::class)->register('zzChoices', function () use (&$askedTenantId): array {
            $askedTenantId = TenantHelper::requireTenantId();

            return [7 => 'Seven', 8 => 'Eight'];
        });

        $fields = zzOptionFields(zzOptionDetail(['fields' => [
            ['field' => 'title', 'type' => 'select', 'options' => ['picklist' => 'zzChoices']],
            ['field' => 'sort', 'type' => 'belongsToMany', 'options' => ['picklist' => 'zzChoices']],
            ['field' => 'status', 'type' => 'select', 'options' => [['value' => 'x', 'label' => 'X']]],
        ]]));
        $offered = [['value' => '7', 'label' => 'Seven'], ['value' => '8', 'label' => 'Eight']];

        expect($fields['title']['field']['options'])->toBe($offered)
            ->and($fields['sort']['field']['options'])->toBe($offered)
            ->and($fields['status']['field']['options'])->toBe([['value' => 'x', 'label' => 'X']])
            ->and($askedTenantId)->toBe((int) $this->user->selected_tenant_id);
    });

    it('starts a select with its first option unless a placeholder asks', function (): void {
        $options = ['options' => [['value' => 'open', 'label' => 'Open'], ['value' => 'done', 'label' => 'Done']]];
        $detail = zzOptionDetail(['fields' => [
            ['field' => 'title', 'type' => 'text'],
            ['field' => 'status', 'type' => 'select', ...$options],
            ['field' => 'amount', 'type' => 'select', 'placeholder' => 'Choose', ...$options],
        ]]);

        expect($detail['record']['status'])->toBe('open')
            ->and($detail['record']['amount'] ?? null)->not->toBe('open');
    });

    it('saves the fields of a block like its own', function (): void {
        $this->writeItemScreens(detail: ['fields' => [['type' => 'block', 'title' => 'More', 'fields' => [['field' => 'title', 'type' => 'text', 'required' => true]]]]]);

        $this->postJson('/zz-items', ['record' => ['title' => '']])->assertJsonValidationErrors('title');
        $this->postJson('/zz-items', ['record' => ['title' => 'Cup']])->assertSuccessful();

        expect(ZzScreenItem::query()->where('title', 'Cup')->exists())->toBeTrue();
    });

    it('formats the answer of a lookup field by `valueType:`', function (string $type): void {
        $detail = zzOptionDetail(['fields' => [['type' => 'lookup', 'label' => 'Length', 'lookup' => 'zz_item_title_length', 'valueType' => $type]]], "/zz-items/{$this->item->id}/edit");

        expect((string) json_encode($detail['form'], JSON_UNESCAPED_UNICODE))->toContain('"value":' . json_encode(ListCellFormatter::format(3, ['type' => $type]), JSON_UNESCAPED_UNICODE));
    })->with(['text', 'currency']);

    it('explains a field that is no column to a client by its help text', function (): void {
        $this->writeItemScreens(detail: ['channels' => ['mcp'], 'fields' => [['field' => 'title', 'type' => 'text'], ['field' => 'zz_figure', 'type' => 'text', 'helpText' => 'As printed']]]);

        $fields = collect(app(ResourceGateway::class)->schema('zz_screen_item', ResourceContext::mcp())['fields'])->keyBy('name');

        expect($fields['zz_figure']['description'])->toBe('As printed');
    });
});

describe('the buttons of a form', function (): void {
    it('lead to a page, on a new record only with `requiresId: false`, and ask their question', function (): void {
        $layout = ['actions' => [
            ['label' => 'Overview', 'route' => 'zz.items.index', 'in' => 'page', 'icon' => 'list', 'requiresId' => false, 'confirm' => 'Leave the form?'],
            ['label' => 'Read', 'route' => 'zz.items.show', 'arguments' => ['modelId' => '$modelId', 'title' => '$record.title']],
            ['label' => 'Gone', 'route' => 'zz.nowhere'],
        ]];
        $new = zzOptionDetail($layout)['page']['actions'];
        $saved = zzOptionDetail($layout, "/zz-items/{$this->item->id}/edit")['page']['actions'];

        expect(array_column($new, 'label'))->toBe(['Overview'])
            ->and($new[0])->toMatchArray(['icon' => 'list', 'confirm' => 'Leave the form?', 'link' => ['url' => '/zz-items', 'modal' => false, 'newTab' => false]])
            ->and(array_column($saved, 'label'))->toBe(['Overview', 'Read'])
            ->and($saved[1])->toMatchArray(['confirm' => null, 'link' => ['url' => "/zz-items/{$this->item->id}?title=Pen", 'modal' => true, 'newTab' => false]]);
    });

    it('open a lookup in a new tab once the record is saved', function (): void {
        $layout = ['actions' => [['label' => 'Length', 'lookup' => 'zz_item_title_length']]];

        expect(zzOptionDetail($layout)['page']['actions'])->toBe([])
            ->and(zzOptionDetail($layout, "/zz-items/{$this->item->id}/edit")['page']['actions'][0]['link'])->toBe(['url' => "/zz-items/{$this->item->id}/lookups/zz_item_title_length", 'modal' => false, 'newTab' => true]);
    });

    it('open a dialog, or name why it cannot run and lead nowhere', function (): void {
        $archive = fn(): array => zzOptionDetail(['actions' => [['label' => 'Archive', 'dialog' => 'archive_zz_item']]], "/zz-items/{$this->item->id}/edit")['page']['actions'][0];

        expect($archive())->toMatchArray(['unavailable' => null, 'link' => [
            'url' => route('zz.items.dialog', ['modelId' => $this->item->id, 'dialog' => 'archive_zz_item'], absolute: false), 'modal' => true, 'newTab' => false,
        ]]);

        $this->item->update(['title' => 'Locked']);

        expect($archive())->toMatchArray(['label' => 'Archive', 'unavailable' => 'The item is locked.', 'link' => null, 'url' => null]);
    });

    it('say which step cannot be undone', function (): void {
        $actions = zzOptionDetail(['actions' => [
            ['label' => 'Lost', 'action' => 'mark_zz_item_lost'],
            ['label' => 'Done', 'action' => 'mark_zz_item_done'],
            ['label' => 'Overview', 'route' => 'zz.items.index'],
        ]], "/zz-items/{$this->item->id}/edit")['page']['actions'];

        expect(array_column($actions, 'destructive', 'label'))->toBe(['Lost' => true, 'Done' => false, 'Overview' => false]);
    });
});

it('reads a list and a record anew every `poll:` seconds, at most every five', function (?int $poll, ?int $seconds): void {
    expect(zzOptionList(['poll' => $poll])['poll'])->toBe($seconds)
        ->and(zzOptionDetail(['poll' => $poll], "/zz-items/{$this->item->id}/edit")['page']['poll'])->toBe($seconds);
})->with([
    'without it' => [null, null],
    'as often as named' => [15, 15],
    'more often than allowed' => [1, 5],
]);

it('names the position of the modal a list and a form ask for', function (): void {
    expect(zzOptionList(['modalPosition' => 'right'])['modalPosition'])->toBe('right')
        ->and(zzOptionList([])['modalPosition'])->toBe('center')
        ->and(zzOptionDetail(['modalPosition' => 'right'])['page']['modalPosition'])->toBe('right')
        ->and(zzOptionDetail([])['page']['modalPosition'])->toBe('center');
});

it('runs a step only on the channels its class names, whatever its screens open', function (): void {
    $this->writeItemScreens(['columns' => [['field' => 'title'], ['field' => 'action', 'actions' => [
        ['label' => 'Print', 'action' => 'print_zz_item_label'],
        ['label' => 'Lost', 'action' => 'mark_zz_item_lost'],
    ]]]]);
    $offered = fn(ResourceContext $context): array => array_map(fn(ResourceAction $action): string => $action->name, app(ResourceGateway::class)->actions('zz_screen_item', $context));

    expect($offered(ResourceContext::screen()))->toContain('print_zz_item_label', 'mark_zz_item_lost')
        ->and($offered(ResourceContext::mcp()))->toContain('mark_zz_item_lost')->not->toContain('print_zz_item_label')
        ->and(fn() => app(ResourceGateway::class)->act('zz_screen_item', 'print_zz_item_label', ResourceContext::mcp(), $this->item->id))->toThrow(StepNotOfferedException::class);
});
