<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Resources\Api\MembershipTokens;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Resources\ResourceRegistry;
use Noerd\Tests\Support\StringKeys\Resources\ZzUlidNoteResource;
use Noerd\Tests\Support\StringKeys\ZzUlidNote;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $user = actingAsNoerdUserForApp('ZZULID');
    $this->tenantId = $user->selected_tenant_id;

    Schema::create('zz_ulid_notes', function (Blueprint $table): void {
        $table->ulid('id')->primary();
        $table->foreignId('tenant_id');
        $table->string('title');
        $table->timestamps();
    });

    $channels = ['screen', 'api'];
    writeScreenYaml('zzulid::zz-ulid-notes-list', ['channels' => $channels, 'columns' => [['field' => 'title', 'label' => 'Title']], 'bulkActions' => [['label' => 'Retitle', 'dialog' => 'retitle_zz_ulid_note']]]);
    writeScreenYaml('zzulid::zz-ulid-note-detail', ['channels' => $channels, 'fields' => [['field' => 'title', 'type' => 'text']]], 'detail');

    app(ResourceDirectory::class)->addNamespace('Noerd\\Tests\\Support\\StringKeys\\Resources');
    StaticConfigHelper::flushRuntimeCaches();
    Route::middleware(['web', 'noerd'])->group(fn() => Route::noerd('zz-ulid-notes', ZzUlidNoteResource::class)->name('zz.ulid-notes'));
    Route::getRoutes()->refreshNameLookups();
});

afterEach(function (): void {
    Schema::dropIfExists('zz_ulid_notes');
    File::deleteDirectory(appConfigsPath('zzulid'));
    app(ResourceDirectory::class)->forget();
    StaticConfigHelper::flushRuntimeCaches();
});

it('takes a ULID in its routes and its identifier', function (): void {
    $resource = app(ResourceRegistry::class)->get('zz_ulid_note');

    expect($resource->hasIntegerKey())->toBeFalse()
        ->and($resource->identifierFields()[0]->describe()['type'])->toBe('string')
        ->and(Route::getRoutes()->getByName('zz.ulid-notes.edit')->wheres['modelId'])->not->toBe('[0-9]+');
});

it('lists, opens and saves a record with a ULID key on the screen', function (): void {
    $note = ZzUlidNote::query()->forceCreate(['tenant_id' => $this->tenantId, 'title' => 'First']);

    expect(collect($this->get(route('zz.ulid-notes.index'))->assertOk()->inertiaProps('list.rows'))->pluck('id')->all())->toBe([$note->id]);

    $this->get(route('zz.ulid-notes.edit', ['modelId' => $note->id]))
        ->assertOk()
        ->assertInertia(fn(AssertableInertia $page) => $page->where('detail.record.title', 'First'));

    $this->put(route('zz.ulid-notes.update', ['modelId' => $note->id]), ['record' => ['title' => 'Renamed']], TestCase::FRAME_WRITE)->assertOk();

    expect($note->refresh()->title)->toBe('Renamed');

    $this->get('/zz-ulid-notes/' . mb_strtolower((string) str()->ulid()) . '/edit')->assertNotFound();
});

it('reads and changes a record with a ULID key over REST', function (): void {
    $note = ZzUlidNote::query()->forceCreate(['tenant_id' => $this->tenantId, 'title' => 'First']);
    $token = MembershipTokens::issue(NoerdAuth::user(), (int) $this->tenantId);

    $this->withToken($token)->getJson("/api/resources/zz_ulid_notes/{$note->id}")
        ->assertOk()
        ->assertJsonPath('data.id', $note->id)
        ->assertJsonPath('data.title', 'First');

    $this->withToken($token)->patchJson("/api/resources/zz_ulid_notes/{$note->id}", ['title' => 'Over REST'])->assertOk();

    expect($note->refresh()->title)->toBe('Over REST');

    $this->withToken($token)->getJson('/api/resources/zz_ulid_notes/' . str()->ulid())->assertNotFound();
});

it('runs a dialog on ticked rows with a ULID key', function (): void {
    writeScreenYaml('zzulid::retitle-zz-ulid-note-dialog', ['fields' => [['field' => 'title', 'type' => 'text', 'required' => true]]], 'dialog');
    StaticConfigHelper::flushRuntimeCaches();
    $notes = collect(['First', 'Second'])->map(fn(string $title): ZzUlidNote => ZzUlidNote::query()->forceCreate(['tenant_id' => $this->tenantId, 'title' => $title]));

    $this->post(route('zz.ulid-notes.type-dialog', ['dialog' => 'retitle_zz_ulid_note']), ['ids' => $notes->pluck('id')->all(), 'record' => ['title' => 'Same']], TestCase::FRAME_WRITE)->assertOk();

    expect(ZzUlidNote::query()->pluck('title')->all())->toBe(['Same', 'Same']);
});
