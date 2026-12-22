<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Noerd\Data\FieldTypeDefinition;
use Noerd\Helpers\AccessHelper;
use Noerd\Lint\ResourceLayoutLinter;
use Noerd\Resources\Field;
use Noerd\Resources\Operation;
use Noerd\Resources\ResourceAction;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceGateway;
use Noerd\Resources\ResourceRegistry;
use Noerd\Services\FieldTypeRegistryService;
use Noerd\Tests\Support\ScreenOnly\Resources\ZzScreenItemResource;
use Noerd\Tests\Support\ScreenOnly\ZzScreenItem;
use Noerd\Tests\Support\ServesScreenItems;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, ServesScreenItems::class);

beforeEach(function (): void {
    actingAsNoerdUserForApp('ZZSCREEN');
    $this->writeItemList(['about' => 'A made-up item of a parent.', 'channels' => ['screen', 'mcp'], 'scopes' => ['zz_parent_id']]);
    $this->writeItemDetail(['channels' => ['screen', 'api', 'mcp'], 'scopes' => ['zz_parent_id'], 'actions' => [['label' => 'Done', 'action' => 'mark_zz_item_done']]]);
    $this->gateway = app(ResourceGateway::class);
});

it('is named by its class and described by its screens', function (): void {
    $resource = app(ResourceRegistry::class)->get('zz_screen_item');

    expect($resource)->toBeInstanceOf(ZzScreenItemResource::class)
        ->and($resource->plural())->toBe('zz_screen_items')
        ->and($resource->label())->toBe('zz screen item')
        ->and($resource->about())->toBe('A made-up item of a parent.')
        ->and($resource->channels())->toEqualCanonicalizing(['api', 'mcp']);
});

it('takes its operations and hints from its class', function (): void {
    $resource = app(ResourceRegistry::class)->get('zz_screen_item');

    expect($resource->operations())->toBe([Operation::List, Operation::Get, Operation::Create, Operation::Update])
        ->and($resource->hint(Operation::Update))->toBe('An item keeps its parent.');
});

it('is no resource while its class has no YAML', function (): void {
    expect(app(ResourceRegistry::class)->has('zz_no_screen'))->toBeFalse();
});

describe('the fields', function (): void {
    beforeEach(function (): void {
        app(FieldTypeRegistryService::class)->register('zzPlan', FieldTypeDefinition::element('zzscreen::plan')->binds(fn(array $field): array => [
            'type' => 'map',
            'nullable' => true,
            'writeOnly' => true,
            'createOnly' => ($field['once'] ?? false) === true,
        ]));
        $this->writeItemList(['columns' => [['field' => 'title', 'label' => 'Title'], ['field' => 'shout', 'label' => 'Shout']]]);
        $this->writeItemList(['columns' => [['field' => 'opened_on', 'label' => 'Opened', 'type' => 'date']]], 'cards');
        $this->writeItemDetail([
            'actions' => [['label' => 'Done', 'action' => 'mark_zz_item_done', 'showIf' => 'is_open']],
            'fields' => [
                ['field' => 'title', 'type' => 'text'],
                ['field' => 'shout', 'type' => 'text', 'readOnly' => true],
                ['field' => 'zz_parent_id', 'type' => 'text'],
                ['field' => 'plan', 'type' => 'zzPlan', 'once' => true],
            ],
        ]);
    });

    it('are the columns of the table and what else the screens name', function (): void {
        $fields = collect(app(ResourceRegistry::class)->get('zz_screen_item')->fields())->keyBy(fn(Field $field): string => $field->name);

        expect($fields->keys()->all())->toEqualCanonicalizing(['zz_parent_id', 'title', 'status', 'amount', 'sort', 'due_on', 'created_at', 'updated_at', 'shout', 'plan', 'opened_on', 'is_open'])
            ->and($fields['shout']->isReadOnly())->toBeTrue()
            ->and($fields['opened_on']->type())->toBe('date')
            ->and($fields['is_open']->isReadOnly())->toBeTrue()
            ->and($fields['zz_parent_id']->isReadOnly())->toBeTrue()
            ->and($fields['plan']->isWriteOnly())->toBeTrue()
            ->and($fields['plan']->isCreateOnly())->toBeTrue();
    });

    it('are read and written as their types say', function (): void {
        $item = $this->gateway->create('zz_screen_item', $this->itemContext(), ['title' => 'First', 'plan' => ['call' => true, 'mail' => true]]);

        expect($item->status)->toBe('planned: call, mail')
            ->and($this->gateway->read('zz_screen_item', $this->itemContext(), $item->id))
            ->toMatchArray(['title' => 'First', 'shout' => 'FIRST', 'is_open' => true, 'plan' => null]);

        $this->gateway->update('zz_screen_item', $this->itemContext(), $item->id, ['title' => 'Renamed']);

        expect(fn() => $this->gateway->update('zz_screen_item', $this->itemContext(), $item->id, ['title' => 'Again', 'plan' => ['call' => true]]))
            ->toThrow(ValidationException::class)
            ->and($item->refresh()->title)->toBe('Renamed')
            ->and($item->status)->toBe('planned: call, mail');
    });

    it('are reported by the linter where nothing computes them', function (): void {
        $issues = collect(app(ResourceLayoutLinter::class)->lint())->filter(fn(array $issue): bool => str_contains($issue['message'], '[zz_screen_item]'));

        expect($issues->pluck('location')->all())->toBe(['opened_on']);
    });
});

describe('the scopes', function (): void {
    it('take the parent on create alone and list the records of a parent', function (): void {
        $item = $this->gateway->create('zz_screen_item', $this->itemContext(), ['title' => 'First', 'zz_parent_id' => 7]);
        $this->screenItem('Other', ['zz_parent_id' => 8]);

        expect($item->zz_parent_id)->toBe(7);

        $this->gateway->update('zz_screen_item', $this->itemContext(), $item->id, ['title' => 'Renamed', 'zz_parent_id' => 7]);
        $titles = fn(array $filters): array => collect($this->gateway->list('zz_screen_item', $this->itemContext(), ['filters' => $filters])->items())->pluck('title')->all();

        expect(fn() => $this->gateway->update('zz_screen_item', $this->itemContext(), $item->id, ['zz_parent_id' => 8]))->toThrow(ValidationException::class)
            ->and($item->refresh()->only(['title', 'zz_parent_id']))->toBe(['title' => 'Renamed', 'zz_parent_id' => 7])
            ->and($titles(['zz_parent_id' => 8]))->toBe(['Other'])
            ->and($titles([]))->toBe([]);
    });

    it('go with a new form to the reactions of its fields', function (): void {
        $this->routeItems();

        $detail = $this->get(route('zz.items.create', ['zz_parent_id' => 7]))->assertOk()->inertiaProps('detail');

        expect($detail['form']['watch'])->toBe(['title'])
            ->and($detail['urls']['change'])->toBe('/zz-items/changed?zz_parent_id=7');

        $this->postJson($detail['urls']['change'], ['field' => 'title', 'record' => ['title' => 'First']])
            ->assertOk()
            ->assertExactJson(['values' => ['status' => 'titled First']]);
    });

    it('narrow an optional one only while it is given', function (): void {
        $this->writeItemList(['scopes' => [['field' => 'zz_parent_id', 'optional' => true]]]);
        $this->screenItem('First', ['zz_parent_id' => 7]);
        $this->screenItem('Other', ['zz_parent_id' => 8]);
        $count = fn(array $filters): int => $this->gateway->list('zz_screen_item', $this->itemContext(ResourceContext::SCREEN), ['filters' => $filters])->total();

        expect($count([]))->toBe(2)
            ->and($count(['zz_parent_id' => 8]))->toBe(1);
    });

    it('narrow the view whose YAML names them, never the list beside it', function (): void {
        $this->writeItemList();
        $this->writeItemList(['title' => 'By status', 'scopes' => [['field' => 'status', 'optional' => true]]], 'by-status');
        $this->routeItems();
        $this->screenItem('Open', ['status' => 'open']);
        $this->screenItem('Done', ['status' => 'done']);
        $rows = fn(array $query): int => count($this->get(route('zz.items.index', $query))->assertOk()->inertiaProps('list.rows'));

        expect($rows(['view' => 'by-status', 'status' => 'open']))->toBe(1)
            ->and($rows(['view' => 'by-status']))->toBe(2)
            ->and($rows(['status' => 'open']))->toBe(2);
    });
});

describe('the steps', function (): void {
    it('are those of its folder a screen names', function (): void {
        $item = $this->screenItem();

        expect(array_map(fn(ResourceAction $action): string => $action->name, $this->gateway->actions('zz_screen_item', $this->itemContext())))
            ->toBe(['mark_zz_item_done'])
            ->and(fn() => $this->gateway->act('zz_screen_item', 'mark_zz_item_lost', $this->itemContext(), $item->id))
            ->toThrow(InvalidArgumentException::class);

        $this->gateway->act('zz_screen_item', 'mark_zz_item_done', $this->itemContext(), $item->id);

        expect($item->refresh()->status)->toBe('done');
    });

    it('take no input from a machine client, which would read a success', function (): void {
        $item = $this->screenItem();
        $run = fn(string $channel): mixed => $this->gateway->act('zz_screen_item', 'mark_zz_item_done', $this->itemContext($channel), $item->id, ['reason' => 'x']);

        expect(fn() => $run(ResourceContext::MCP))->toThrow(ValidationException::class, 'Unknown name: reason. Allowed: -.')
            ->and($item->refresh()->status)->toBeNull();

        $run(ResourceContext::SCREEN);

        expect($item->refresh()->status)->toBe('done');
    });

    it('run only for a person who holds the named action they require', function (): void {
        $this->writeItemDetail(['actions' => [['label' => 'Archive', 'dialog' => 'archive_zz_item']]]);
        $item = $this->screenItem();
        $holdsAction = false;
        Gate::define(AccessHelper::ACTION_GATE, function (mixed $user, string $key) use (&$holdsAction): bool {
            return $key !== 'zz_archive' || $holdsAction;
        });

        expect(fn() => $this->gateway->act('zz_screen_item', 'archive_zz_item', $this->itemContext(), $item->id))->toThrow(AuthorizationException::class)
            ->and($item->refresh()->status)->toBeNull();

        $holdsAction = true;
        $this->gateway->act('zz_screen_item', 'archive_zz_item', $this->itemContext(), $item->id);

        expect($item->refresh()->status)->toBe('archived');
    });
});

it('tells what a write answered once on the form, and a machine client with the record', function (): void {
    $this->routeItems();
    $this->post(route('zz.items.store', ['zz_parent_id' => 7]), ['record' => ['title' => 'Secret']], TestCase::FRAME_WRITE)->assertOk();
    $item = ZzScreenItem::query()->sole();
    $form = fn(): mixed => $this->get(route('zz.items.edit', ['modelId' => $item->id, 'zz_parent_id' => 7]))->inertiaProps('detail.answer');

    expect($form())->toBe(['message' => 'Zz created.', 'lines' => [['label' => 'Code', 'value' => 'zz-1234', 'secret' => true]]])
        ->and($form())->toBeNull();

    $written = $this->gateway->create('zz_screen_item', $this->itemContext(), ['title' => 'Secret', 'zz_parent_id' => 7]);
    $plain = $this->gateway->create('zz_screen_item', $this->itemContext(), ['title' => 'Plain', 'zz_parent_id' => 7]);

    expect($this->gateway->answerOf($written)['lines'][0]['value'])->toBe('zz-1234')
        ->and($this->gateway->answerOf($plain))->toBeNull();
});
