<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Noerd\Enums\OutsideChannels;
use Noerd\Lint\ChannelStructureLinter;
use Noerd\Models\NoerdSettings;
use Noerd\Settings\SettingsRegistry;
use Noerd\Tests\Support\ScreenOnly\Resources\ZzScreenItemResource;
use Noerd\Tests\Support\ServesScreenItems;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, ServesScreenItems::class);

/**
 * The places the linter names, the core's own included.
 *
 * @return list<string>
 */
function zzStructureIssues(): array
{
    Route::getRoutes()->refreshNameLookups();

    return array_column(app(ChannelStructureLinter::class)->lint(), 'location');
}

it('accepts the routes of the core and the pages of a resource', function (): void {
    actingAsNoerdUserForApp('ZZSCREEN');
    $this->writeItemList();
    $this->writeItemDetail(['actions' => [['label' => 'Archive', 'dialog' => 'archive_zz_item']]]);
    $this->routeItems();

    expect(zzStructureIssues())->toBe([]);
});

it('reports a route behind the guard of noerd that writes and names no reason', function (array $middleware, array $reported): void {
    Route::middleware($middleware)->group(function (): void {
        Route::post('zz-write', fn() => null)->name('zz.write');
        Route::get('zz-read', fn() => null)->name('zz.read');
        Route::post('zz-account', fn() => null)->name('zz.account')->outsideChannels(OutsideChannels::Account);
    });

    expect(zzStructureIssues())->toBe($reported);
})->with([
    'the group of noerd' => [['noerd'], ['zz.write']],
    'the guard' => [['web', 'auth:noerd'], ['zz.write']],
    'one of several guards' => [['web', 'auth:web,noerd'], ['zz.write']],
    'noerd-auth' => [['noerd-auth'], ['zz.write']],
    'the default guard' => [['web', 'auth'], ['zz.write']],
    'another guard' => [['web', 'auth:web'], []],
    'the login pages' => [['noerd-guest'], []],
    'no sign-in' => [['web'], []],
]);

it('accepts a write beside a resource only for an operation the resource offers', function (): void {
    $this->writeItemList();
    $this->writeItemDetail();
    Route::middleware('noerd')->group(function (): void {
        Route::noerd('zz-items', ZzScreenItemResource::class)->name('zz.items')->only(['action']);
        Route::post('zz-items', fn() => null)->name('zz.items.store');
        Route::delete('zz-items/{modelId}', fn() => null)->name('zz.items.destroy');
        Route::post('zz-loose', fn() => null)->name('zz.loose.store');
    });

    expect(zzStructureIssues())->toBe(['zz.items.destroy', 'zz.loose.store']);
});

it('reports a step and a lookup a screen names that no class answers', function (): void {
    actingAsNoerdUserForApp('ZZSCREEN');
    $this->writeItemList(['lookups' => ['zz_open_item_count', 'zz_nothing'], 'columns' => [
        ['field' => 'title', 'label' => 'Title'],
        ['field' => 'action', 'label' => '', 'actions' => [['label' => 'Step', 'action' => 'zz_no_step'], ['label' => 'Archive', 'dialog' => 'archive_zz_item']]],
    ]]);
    $this->writeItemDetail();

    expect(zzStructureIssues())->toBe(['zz_screen_item → zz_nothing', 'zz_screen_item → zz_no_step']);
});

it('reports settings without a page', function (): void {
    app(SettingsRegistry::class)->register('zz-settings', NoerdSettings::class);

    expect(zzStructureIssues())->toBe(['zz-settings']);
});
