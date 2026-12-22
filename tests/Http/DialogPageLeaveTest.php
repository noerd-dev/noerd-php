<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Noerd\Tests\Support\ScreenOnly\ZzScreenItem;
use Noerd\Tests\Support\UsesScreenItems;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, UsesScreenItems::class);

beforeEach(function (): void {
    actingAsNoerdUserForApp('ZZSCREEN');
    $this->writeItemScreens(
        ['actions' => [['label' => 'Import', 'dialog' => 'import_zz_items']]],
        ['actions' => [['label' => 'Archive', 'dialog' => 'archive_zz_item']]],
    );
    writeScreenYaml('zzscreen::archive-zz-item-dialog', ['fields' => [['field' => 'reason', 'type' => 'text']]], 'dialog');
    writeScreenYaml('zzscreen::import-zz-items-dialog', ['fields' => [['field' => 'title', 'type' => 'text']]], 'dialog');
    $this->routeItems();

    $this->item = ZzScreenItem::create(['title' => 'Crate']);
    $this->archive = route('zz.items.dialog', ['modelId' => $this->item->id, 'dialog' => 'archive_zz_item'], absolute: false);
});

it('leaves a dialog opened as a page for the form of its record', function (): void {
    $form = "/zz-items/{$this->item->id}/edit";

    expect($this->get($this->archive)->assertOk()->inertiaProps('leave'))->toBe($form);

    $this->from($this->archive)->post($this->archive, ['record' => ['reason' => 'old']])->assertRedirect($form);

    expect($this->item->fresh()->status)->toBe('old');
});

it('leaves a dialog without a record opened as a page for the list', function (): void {
    $import = route('zz.items.type-dialog', ['dialog' => 'import_zz_items'], absolute: false);

    $this->from($import)->post($import, ['record' => ['title' => 'Cup']])->assertRedirect('/zz-items');

    expect(ZzScreenItem::query()->where('title', 'Cup')->exists())->toBeTrue();
});

it('closes a dialog in a modal and leads it nowhere', function (): void {
    $this->post($this->archive, ['record' => ['reason' => 'old']], TestCase::FRAME_WRITE)
        ->assertOk()
        ->assertJson(['close' => true, 'redirect' => null]);
});
