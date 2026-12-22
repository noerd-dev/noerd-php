<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Noerd\Resources\ResourceGateway;
use Noerd\Resources\ResourceList;
use Noerd\Tests\Support\ScreenOnly\Resources\ZzScreenItemResource;
use Noerd\Tests\Support\ScreenOnly\ZzScreenItem;
use Noerd\Tests\Support\ServesScreenItems;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, ServesScreenItems::class);

/**
 * A layout hook that lays further keys over the named fields of a form, over all of them without a name.
 *
 * @param  array<string, mixed>  $keys
 */
function zzHookFields(array $keys, ?string $name = null): Closure
{
    return fn(array $layout): array => [...$layout, 'fields' => array_map(
        fn(array $field): array => $name === null || $field['field'] === $name ? [...$field, ...$keys] : $field,
        $layout['fields'],
    )];
}

beforeEach(function (): void {
    actingAsNoerdUserForApp('ZZSCREEN');
    ZzScreenItemResource::$operations = ['list', 'get', 'create', 'update', 'delete'];
    $this->writeItemList(['scopes' => ['zz_parent_id'], 'enableBulkDelete' => true]);
    $this->writeItemDetail(['scopes' => ['zz_parent_id']]);
    $this->item = $this->screenItem('First', ['status' => 'open', 'zz_parent_id' => 7]);
    $this->gateway = app(ResourceGateway::class);
    $this->update = fn(array $data): ZzScreenItem => $this->gateway->update('zz_screen_item', $this->itemContext(), $this->item->id, $data);
});

it('asks the rules of the form once per call, with the record and its scopes', function (): void {
    $asked = [];
    ZzScreenItemResource::$detailLayoutHook = function (array $layout, array $query, ?string $modelId) use (&$asked): array {
        $asked[] = [$query, $modelId];

        return $layout;
    };

    ($this->update)(['title' => 'Second']);
    $this->gateway->delete('zz_screen_item', $this->itemContext(), $this->item->id);
    $this->gateway->create('zz_screen_item', $this->itemContext(), ['title' => 'Third', 'zz_parent_id' => 8]);
    $this->gateway->schema('zz_screen_item', $this->itemContext());

    expect($asked)->toBe([
        [['zz_parent_id' => 7], (string) $this->item->id],
        [['zz_parent_id' => 7], (string) $this->item->id],
        [['zz_parent_id' => 8], null],
        [[], null],
    ]);
});

it('refuses a field the form of the record locks on every channel, not one only the screen locks', function (): void {
    ZzScreenItemResource::$screenLayoutHook = zzHookFields(['readOnly' => true], 'title');

    expect(($this->update)(['title' => 'Second'])->title)->toBe('Second');

    ZzScreenItemResource::$detailLayoutHook = zzHookFields(['readOnly' => true], 'title');

    expect(fn() => ($this->update)(['title' => 'Third']))->toThrow(ValidationException::class)
        ->and(($this->update)(['title' => 'Second', 'status' => 'done'])->status)->toBe('done');
});

it('changes and deletes no record whose form is locked', function (): void {
    ZzScreenItemResource::$detailLayoutHook = fn(array $layout): array => [...$layout, 'readOnly' => true];

    expect(fn() => ($this->update)(['status' => 'done']))->toThrow(AuthorizationException::class)
        ->and(fn() => $this->gateway->delete('zz_screen_item', $this->itemContext(), $this->item->id))->toThrow(AuthorizationException::class)
        ->and($this->item->refresh()->status)->toBe('open');
});

it('answers and describes no field the form of the record drops', function (): void {
    ZzScreenItemResource::$detailLayoutHook = fn(array $layout): array => [...$layout, 'fields' => [$layout['fields'][0]]];

    expect($this->gateway->read('zz_screen_item', $this->itemContext(), $this->item->id))->toHaveKey('title')->not->toHaveKey('status')
        ->and(array_column($this->gateway->schema('zz_screen_item', $this->itemContext())['fields'], 'name'))->not->toContain('status');
});

describe('a rule that reads its own resource', function (): void {
    it('gets the YAML itself, without asking the rule for it', function (): void {
        $calls = 0;
        ZzScreenItemResource::$detailLayoutHook = function (array $layout, array $query, ?string $modelId) use (&$calls): array {
            $calls++;
            $read = $this->gateway->read('zz_screen_item', $this->itemContext(), $modelId);

            return [...$layout, 'readOnly' => $read['title'] === 'First'];
        };

        expect(fn() => ($this->update)(['title' => 'Second']))->toThrow(AuthorizationException::class)
            ->and($calls)->toBe(1);
    });

    it('is asked by the next call after a call in which it failed', function (): void {
        ZzScreenItemResource::$detailLayoutHook = fn(): array => throw new RuntimeException('Zz');

        expect(fn() => $this->gateway->read('zz_screen_item', $this->itemContext(), $this->item->id))->toThrow(RuntimeException::class);

        ZzScreenItemResource::$detailLayoutHook = fn(array $layout): array => [...$layout, 'readOnly' => true];

        expect(fn() => $this->gateway->delete('zz_screen_item', $this->itemContext(), $this->item->id))->toThrow(AuthorizationException::class);
    });
});

it('draws the screen on top of the rules of the form and holds both for its writes', function (): void {
    $this->routeItems();
    ZzScreenItemResource::$detailLayoutHook = zzHookFields(['label' => 'Rules']);
    ZzScreenItemResource::$screenLayoutHook = fn(array $layout): array => zzHookFields(['label' => "{$layout['fields'][0]['label']} and screen", 'readOnly' => true])($layout);
    $query = ['modelId' => $this->item->id, 'zz_parent_id' => 7];

    $this->get(route('zz.items.edit', $query))
        ->assertInertia(fn(AssertableInertia $page) => $page->where('detail.form.panels.0.block.fields.0.field.label', 'Rules and screen'));
    $this->put(route('zz.items.update', $query), ['record' => ['title' => 'Second']]);

    expect($this->item->refresh()->title)->toBe('First');
});

it('deletes the free records of a selection and keeps the locked ones', function (): void {
    $this->routeItems();
    $locked = $this->screenItem('Locked', ['zz_parent_id' => 7]);
    ZzScreenItemResource::$detailLayoutHook = fn(array $layout, array $query, ?string $modelId): array => [...$layout, 'readOnly' => $modelId === (string) $locked->id];

    $this->post(route('zz.items.bulk', ['action' => ResourceList::DELETE_SELECTED, 'zz_parent_id' => 7]), ['ids' => [$this->item->id, $locked->id]]);

    expect(ZzScreenItem::query()->pluck('title')->all())->toBe(['Locked']);
});
