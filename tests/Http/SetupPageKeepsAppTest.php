<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia;
use Noerd\Enums\Profile;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdCollectionEntry;
use Noerd\Navigation\SetupCollectionsNavigationProvider;
use Noerd\Tests\Support\SetupScreenLayouts;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, SetupScreenLayouts::class);

beforeEach(function (): void {
    $this->actingAs(createNoerdUserForApp('ZZNAVI', profile: Profile::Admin));
    TenantHelper::setSelectedApp('ZZNAVI');
    $this->collectionPath = $this->writePlacesCollection();
    $this->navigation = appConfigsPath('zznavi/navigation.yml');
    File::ensureDirectoryExists(dirname($this->navigation));
    File::put($this->navigation, "blocks:\n  - title: Zz Data\n    source: collections\n");
});

afterEach(function (): void {
    File::deleteDirectory(dirname($this->navigation));
    File::delete($this->collectionPath);
});

it('stays in the app whose navigation lists the collections', function (): void {
    $this->get(route('noerd.collections.index', ['collection' => 'zz-places']))
        ->assertOk()
        ->assertInertia(fn(AssertableInertia $page) => $page->where('shell.selectedApp', 'ZZNAVI'));
});

it('stays in the app while an entry is opened and saved', function (array $headers): void {
    $this->get(route('noerd.collections.create', ['collection' => 'zz-places']), $headers)->assertOk();

    expect(TenantHelper::getSelectedApp())->toBe('ZZNAVI');

    $this->post(route('noerd.collections.store', ['collection' => 'zz-places']), ['record' => ['data' => ['name' => ['en' => 'Zz Harbour'], 'code' => 'HB']]])->assertRedirect();

    expect(NoerdCollectionEntry::query()->whereRelation('collection', 'collection_key', 'ZZ-PLACES')->count())->toBe(1)
        ->and(TenantHelper::getSelectedApp())->toBe('ZZNAVI');
})->with([
    'above the list' => [TestCase::FRAME_VISIT],
    'as a page' => [[]],
]);

it('opens the setup for a setup page the app does not link', function (): void {
    $this->get(route('noerd.languages.index'))->assertOk();

    expect(TenantHelper::getSelectedApp())->toBe(TenantHelper::SETUP_APP);
});

it('opens the setup when the tenant does not run the selected app', function (): void {
    TenantHelper::getSelectedTenant()->tenantApps()->detach();

    $this->get(route('noerd.collections.index', ['collection' => 'zz-places']))->assertOk();

    expect(TenantHelper::getSelectedApp())->toBe(TenantHelper::SETUP_APP);
});

it('lists the collections for administrators only, without an empty heading', function (): void {
    $keys = fn(): array => array_column(app(SetupCollectionsNavigationProvider::class)->items(), 'key');

    expect($keys())->toContain('zz-places');

    $this->actingAs(createNoerdUserForApp('ZZNAVI'));
    TenantHelper::setSelectedApp('ZZNAVI');

    expect($keys())->toBe([])
        ->and(StaticConfigHelper::getNavigationStructure())->toBe([]);

    $this->get(route('noerd.collections.index', ['collection' => 'zz-places']))->assertForbidden();
});
