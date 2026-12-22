<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Noerd\Helpers\AccessHelper;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceGateway;
use Noerd\Resources\ResourceRefusedException;
use Noerd\Services\PicklistRegistryService;
use Noerd\Tests\Support\ScreenOnly\Dialogs\GreetZzItem;
use Noerd\Tests\Support\ScreenOnly\ZzScreenItem;
use Noerd\Tests\Support\ServesScreenItems;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, ServesScreenItems::class);

beforeEach(function (): void {
    actingAsNoerdUserForApp('ZZSCREEN');
    $this->writeItemDetail(['actions' => [
        ['label' => 'Archive', 'dialog' => 'archive_zz_item'],
        ['label' => 'Greet', 'dialog' => 'greet_zz_item'],
        ['label' => 'Confirm', 'dialog' => 'confirm_zz_item'],
    ]]);
    $this->writeItemList([
        'actions' => [
            ['label' => 'Import', 'dialog' => 'import_zz_items', 'arguments' => ['title' => 'Preset']],
            ['label' => 'Reset', 'action' => 'reset_zz_items'],
        ],
        'bulkActions' => [['label' => 'Archive', 'dialog' => 'archive_zz_item'], ['label' => 'Greet', 'dialog' => 'greet_zz_item'], ['label' => 'Confirm', 'dialog' => 'confirm_zz_item']],
    ]);
    $this->writeItemDialog('archive_zz_item', [['field' => 'reason', 'type' => 'text', 'default' => 'archived']]);
    $this->writeItemDialog('greet_zz_item', [['field' => 'name', 'type' => 'text'], ['field' => 'way', 'type' => 'text']]);
    $this->writeItemDialog('confirm_zz_item', [['field' => 'note', 'type' => 'text']]);
    $this->writeItemDialog('import_zz_items', [['field' => 'title', 'type' => 'text']]);
    $this->routeItems();

    $this->item = $this->screenItem();
    $this->gateway = app(ResourceGateway::class);
    $this->recordDialog = fn(string $dialog): string => route('zz.items.dialog', ['modelId' => $this->item->id, 'dialog' => $dialog], absolute: false);
    $this->typeDialog = fn(string $dialog, array $query = []): string => route('zz.items.type-dialog', ['dialog' => $dialog, ...$query], absolute: false);
});

describe('a dialog of a record', function (): void {
    it('opens from its button in a modal and runs with its fields', function (): void {
        $dialog = ($this->recordDialog)('archive_zz_item');
        $button = $this->get(route('zz.items.edit', ['modelId' => $this->item->id]))->inertiaProps('detail.page.actions.0');

        expect($button['link'])->toBe(['url' => $dialog, 'modal' => true, 'newTab' => false])
            ->and($button['url'])->toBeNull();

        $this->get($dialog)
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->component('noerd/Dialog')
                ->where('detail.record.reason', 'archived')
                ->where('detail.urls.save', $dialog));
        $this->post($dialog, ['record' => ['reason' => 'old', 'title' => 'ignored']], TestCase::FRAME_WRITE)->assertOk()->assertJson(['close' => true]);

        expect($this->item->refresh()->only(['title', 'status']))->toBe(['title' => 'First', 'status' => 'old']);
    });

    it('is no page while its name is unknown or no screen offers it', function (): void {
        $this->get(($this->recordDialog)('unknown'))->assertNotFound();

        $this->writeItemDetail();
        $this->writeItemList();

        $this->get(($this->recordDialog)('archive_zz_item'))->assertNotFound();
        $this->post(($this->typeDialog)('archive_zz_item'), [], TestCase::FRAME_WRITE)->assertNotFound();
    });

    it('shows why it cannot run in place of its send button and refuses the run on every channel', function (): void {
        GreetZzItem::$unavailable = 'No provider is set up.';

        $this->get(($this->recordDialog)('greet_zz_item'))
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->where('detail.form.panels.0.block.fields.0.type', 'notice')
                ->where('detail.form.panels.0.block.fields.0.field.label', 'No provider is set up.')
                ->where('detail.page.canSave', false));

        expect(fn() => $this->gateway->act('zz_screen_item', 'greet_zz_item', $this->itemContext(), $this->item->id, ['name' => 'Ada']))
            ->toThrow(ResourceRefusedException::class, 'No provider is set up.');
    });

    it('refuses a field it does not have to a machine client, which would read a success', function (): void {
        expect(fn() => $this->gateway->act('zz_screen_item', 'greet_zz_item', $this->itemContext(ResourceContext::MCP), $this->item->id, ['name' => 'Ada', 'wai' => 'left']))
            ->toThrow(ValidationException::class, 'Unknown name: wai. Allowed: name, way.');
    });

    it('runs on its own routes alone, never on those of an action', function (): void {
        $this->postJson(route('zz.items.action', ['modelId' => $this->item->id, 'action' => 'greet_zz_item']), ['record' => ['name' => 'Ada']])->assertNotFound();
        $this->postJson(route('zz.items.bulk', ['action' => 'import_zz_items']), ['record' => ['title' => 'X']])->assertNotFound();
    });
});

describe('a dialog of ticked rows', function (): void {
    it('opens from the bulk action of the list and runs on each of them', function (): void {
        $second = $this->screenItem('Second');
        $dialog = ($this->typeDialog)('archive_zz_item', ['ids' => [$this->item->id, $second->id]]);
        $bulk = collect($this->get(route('zz.items.index'))->inertiaProps('list.bulkActions'))->firstWhere('name', 'archive_zz_item');

        expect($bulk['modal'])->toBeTrue()
            ->and($bulk['url'])->toBe(($this->typeDialog)('archive_zz_item'));

        $this->get($dialog)
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->component('noerd/Dialog')
                ->where('detail.record.reason', 'archived')
                ->where('detail.page.canSave', true));
        $this->post($dialog, ['record' => ['reason' => 'old']], TestCase::FRAME_WRITE)->assertOk();

        expect(ZzScreenItem::query()->pluck('status')->all())->toBe(['old', 'old']);
    });

    it('is closed to a person without the named action it requires', function (): void {
        Gate::define(AccessHelper::ACTION_GATE, fn(mixed $user, string $key): bool => $key !== 'zz_archive');

        $this->get(($this->typeDialog)('archive_zz_item', ['ids' => [$this->item->id]]))->assertForbidden();
    });

    it('runs on every row it may and names the refusal of the others', function (): void {
        $locked = $this->screenItem('Locked');

        $this->post(($this->typeDialog)('archive_zz_item', ['ids' => [$this->item->id, $locked->id]]), ['record' => ['reason' => 'old']], TestCase::FRAME_WRITE)
            ->assertUnprocessable()
            ->assertJsonPath('message', '1/2 — The item is locked.');

        expect($this->item->refresh()->status)->toBe('old')
            ->and($locked->refresh()->status)->toBeNull();
    });

    it('is refused while it runs on one record at a time, even when the list names it', function (): void {
        $second = $this->screenItem('Second');

        $this->post(($this->typeDialog)('confirm_zz_item', ['ids' => [$this->item->id, $second->id]]), ['record' => ['note' => 'seen']], TestCase::FRAME_WRITE)->assertForbidden();

        expect(ZzScreenItem::query()->whereNotNull('status')->exists())->toBeFalse();
    });
});

describe('a step without a record', function (): void {
    it('opens as a dialog from the header of the list, started by its arguments', function (): void {
        $dialog = ($this->typeDialog)('import_zz_items', ['title' => 'Preset']);

        expect($this->get(route('zz.items.index'))->inertiaProps('list.header.primary.0.link'))->toBe(['url' => $dialog, 'modal' => true, 'newTab' => false]);

        $this->get($dialog)->assertOk()->assertInertia(fn(AssertableInertia $page) => $page
            ->component('noerd/Dialog')
            ->where('detail.urls.save', $dialog)
            ->where('detail.record.title', 'Preset'));
        $this->post($dialog, ['record' => ['title' => 'Kettle']], TestCase::FRAME_WRITE)
            ->assertOk()
            ->assertJsonPath('flash.message', 'Imported Kettle.');

        expect(ZzScreenItem::query()->where('title', 'Kettle')->exists())->toBeTrue();
    });

    it('runs as an action at once from the header of the list, with the question of its class', function (): void {
        ZzScreenItem::query()->update(['status' => 'done']);
        $reset = route('zz.items.bulk', ['action' => 'reset_zz_items'], absolute: false);

        expect($this->get(route('zz.items.index'))->inertiaProps('list.header.primary.1'))->toMatchArray([
            'url' => $reset,
            'link' => null,
            'confirm' => 'Clear the status of every item?',
            'destructive' => true,
        ]);

        $this->get(($this->typeDialog)('reset_zz_items'))->assertNotFound();
        $this->post($reset, [], TestCase::FRAME_WRITE)->assertOk()->assertJsonPath('flash.message', 'Reset.');

        expect(ZzScreenItem::query()->whereNotNull('status')->exists())->toBeFalse();
    });

    it('offers the picklist a select of the dialog names', function (): void {
        app(PicklistRegistryService::class)->register('zzImportTitles', fn(): array => ['first' => 'First', 'second' => 'Second']);
        $this->writeItemDialog('import_zz_items', [['field' => 'title', 'type' => 'select', 'options' => ['picklist' => 'zzImportTitles']]]);

        $panels = json_encode($this->get(($this->typeDialog)('import_zz_items'))->assertOk()->inertiaProps('detail.form.panels'));

        expect($panels)->toContain('{"value":"first","label":"First"}')->toContain('{"value":"second","label":"Second"}');
    });
});

describe('a chain of dialogs', function (): void {
    it('leads the frame on after each save, the previous answer shown once above the form', function (): void {
        [$greet, $confirm] = [($this->recordDialog)('greet_zz_item'), ($this->recordDialog)('confirm_zz_item')];
        $import = ($this->typeDialog)('import_zz_items', ['title' => 'From the chain']);

        $this->get($greet)->assertOk()->assertInertia(fn(AssertableInertia $page) => $page->where('previous', null));
        $this->post($greet, ['record' => ['name' => 'Ada']], TestCase::FRAME_WRITE)
            ->assertOk()
            ->assertExactJson(['flash' => null, 'redirect' => $confirm, 'close' => false]);

        $this->get($confirm)->assertOk()->assertInertia(fn(AssertableInertia $page) => $page
            ->component('noerd/Dialog')
            ->where('previous.message', 'Hello Ada.')
            ->where('previous.lines.0', ['label' => 'Code', 'value' => 'zz-42', 'secret' => true])
            ->where('answer', null));
        $this->get($confirm)->assertInertia(fn(AssertableInertia $page) => $page->where('previous', null));

        $this->post($confirm, ['record' => ['note' => 'noted']], TestCase::FRAME_WRITE)
            ->assertOk()
            ->assertJson(['redirect' => $import, 'close' => false]);

        $this->get($import)->assertOk()->assertInertia(fn(AssertableInertia $page) => $page
            ->where('detail.record.title', 'From the chain')
            ->where('previous.message', 'Noted.'));
        $this->post($import, ['record' => ['title' => 'Chained']], TestCase::FRAME_WRITE)
            ->assertOk()
            ->assertJson(['redirect' => null, 'close' => true]);

        expect($this->item->refresh()->status)->toBe('noted')
            ->and(ZzScreenItem::query()->where('title', 'Chained')->exists())->toBeTrue();
    });

    it('names the next dialog to a machine client', function (): void {
        expect($this->gateway->act('zz_screen_item', 'greet_zz_item', $this->itemContext(), $this->item->id, ['name' => 'Ada'])->toArray())->toBe([
            'message' => 'Hello Ada.',
            'lines' => [['label' => 'Code', 'value' => 'zz-42', 'secret' => true]],
            'then' => ['resource' => 'zz_screen_item', 'dialog' => 'confirm_zz_item', 'id' => $this->item->id, 'arguments' => []],
        ]);
    });

    it('ends before a dialog the person may not run, whose answer the frame shows itself', function (): void {
        Gate::define(AccessHelper::ACTION_GATE, fn(mixed $user, string $key): bool => $key !== 'zz_archive');
        $greet = ($this->recordDialog)('greet_zz_item');

        expect($this->gateway->act('zz_screen_item', 'greet_zz_item', $this->itemContext(), $this->item->id, ['name' => 'Ada', 'way' => 'archive'])->then)->toBeNull();

        $this->post($greet, ['record' => ['name' => 'Ada', 'way' => 'archive']], TestCase::FRAME_WRITE)
            ->assertOk()
            ->assertJson(['redirect' => $greet, 'close' => false]);
    });

    it('is left out for several ticked rows', function (): void {
        $second = $this->screenItem('Second');

        $this->post(($this->typeDialog)('greet_zz_item', ['ids' => [$this->item->id, $second->id]]), ['record' => ['name' => 'Ada']], TestCase::FRAME_WRITE)
            ->assertOk()
            ->assertJson(['close' => true]);
    });
});
