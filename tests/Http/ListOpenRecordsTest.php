<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Noerd\Models\NoerdLanguage;
use Noerd\Models\NoerdUser;
use Noerd\Resources\Core\NoerdLanguageResource;
use Noerd\Tests\Support\SetupScreenLayouts;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, SetupScreenLayouts::class);

/**
 * Show the list with this `openRecord:`; null leaves the key out.
 *
 * @param  array<string, mixed>|false|null  $openRecord
 */
function zzOpenRecord(array|false|null $openRecord = null): void
{
    fakeScreenLayout('noerd::setup-languages-list', [
        'openRecord' => $openRecord,
        'actions' => [
            ['label' => 'New', 'route' => 'zz.open-languages.create'],
            ['label' => 'Elsewhere', 'route' => 'zz.open-languages.index', 'in' => 'modal'],
        ],
    ]);
}

/**
 * @return array{url: string, modal: bool, newTab: bool}|null
 */
function zzRowLink(string $list = '/zz-open-languages'): ?array
{
    return test()->get($list)->assertOk()->inertiaProps('list.rows.0.link');
}

/**
 * @param  array<string, string>  $headers
 * @return array{row: bool, create: bool, other: bool}
 */
function zzOpensInModal(array $headers = []): array
{
    $list = test()->get('/zz-open-languages', $headers)->assertOk()->inertiaProps('list');

    return [
        'row' => $list['rows'][0]['link']['modal'],
        'create' => $list['header']['primary'][0]['link']['modal'],
        'other' => $list['header']['primary'][1]['link']['modal'],
    ];
}

beforeEach(function (): void {
    $this->writeLanguageScreens();
    Route::middleware('noerd')->group(function (): void {
        Route::noerd('zz-open-languages', NoerdLanguageResource::class)->name('zz.open-languages');
        Route::noerd('zz-read-languages', NoerdLanguageResource::class)->name('zz.read-languages')->only(['index', 'show']);
    });
    Route::getRoutes()->refreshNameLookups();
    zzOpenRecord();
    config()->set('noerd.lists.open_record', ['as' => 'edit', 'in' => 'modal']);

    $user = NoerdUser::factory()->adminUser()->create();
    $this->actingAs($user);

    NoerdLanguage::query()->delete();
    $this->language = NoerdLanguage::query()->create([
        'tenant_id' => $user->selected_tenant_id, 'code' => 'de', 'name' => 'DE', 'is_active' => true, 'is_default' => true, 'sort_order' => 1,
    ]);
});

it('opens its records and the form of a new one where the YAML says, else where the config does', function (string $config, ?array $yaml, bool $modal): void {
    config()->set('noerd.lists.open_record.in', $config);
    zzOpenRecord($yaml);

    // An action with an `in:` of its own keeps it.
    expect(zzOpensInModal())->toBe(['row' => $modal, 'create' => $modal, 'other' => true]);
})->with([
    'a modal by the config' => ['modal', null, true],
    'a page by the config' => ['page', null, false],
    'a page by the YAML' => ['modal', ['in' => 'page'], false],
    'a modal by the YAML' => ['page', ['in' => 'modal'], true],
]);

it('opens records above a list shown in a modal or embedded in a form', function (string $frame): void {
    zzOpenRecord(['in' => 'page']);

    expect(zzOpensInModal(['X-Noerd-Frame' => $frame]))->toBe(['row' => true, 'create' => true, 'other' => true]);
})->with(['modal', 'embed']);

it('opens the form or the record to read, as the YAML says, else as the config does', function (string $config, ?array $yaml, string $suffix): void {
    config()->set('noerd.lists.open_record.as', $config);
    zzOpenRecord($yaml);

    expect(zzRowLink()['url'])->toBe("/zz-open-languages/{$this->language->id}{$suffix}");
})->with([
    'the form by the config' => ['edit', null, '/edit'],
    'the record by the config' => ['show', null, ''],
    'the record by the YAML' => ['edit', ['as' => 'show'], ''],
    'the form by the YAML' => ['show', ['as' => 'edit'], '/edit'],
]);

it('opens the record to read where its resource has no form', function (): void {
    expect(zzRowLink('/zz-read-languages')['url'])->toBe("/zz-read-languages/{$this->language->id}");
});

it('leads a row to the route the YAML names, with arguments read off the row', function (): void {
    zzOpenRecord(['route' => 'zz.read-languages.show', 'arguments' => ['modelId' => '$id', 'code' => '$code']]);

    expect(zzRowLink())->toMatchArray(['url' => "/zz-read-languages/{$this->language->id}?code=de", 'modal' => true]);
});

it('opens nothing from a row', function (array|false $openRecord): void {
    zzOpenRecord($openRecord);

    expect(zzRowLink())->toBeNull();
})->with([
    'whose list says so' => [false],
    'without a value for an argument of the route' => [['route' => 'zz.read-languages.show', 'arguments' => ['modelId' => '$id', 'code' => '$missing']]],
]);
