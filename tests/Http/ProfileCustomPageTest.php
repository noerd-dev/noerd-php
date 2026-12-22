<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Noerd\Data\ScreenAccess;
use Noerd\Helpers\RoutePrefix;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Helpers\TenantHelper;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Services\CustomPageDirectoryService;
use Noerd\Tests\Support\CustomSheet\CustomPages\ZzMyCorner;
use Noerd\Tests\TestCase;
use Symfony\Component\Yaml\Yaml;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->user = actingAsNoerdUserForApp('ZZPROFILE');

    $path = appConfigsPath('zzscreen/custom/zz-my-corner.yml');
    File::ensureDirectoryExists(dirname($path));
    File::put($path, Yaml::dump(['access' => 'profile', 'channels' => ['screen']]));

    app(ResourceDirectory::class)->addNamespace('Noerd\\Tests\\Support\\CustomSheet\\Resources');
    Route::middleware(['web', 'noerd'])->prefix(RoutePrefix::path('profile'))->group(function (): void {
        Route::noerd('zz-my-corner', ZzMyCorner::class)->name('zz.my-corner');
    });
    Route::getRoutes()->refreshNameLookups();
    app(CustomPageDirectoryService::class)->forget();
    StaticConfigHelper::flushRuntimeCaches();
});

afterEach(function (): void {
    File::deleteDirectory(appConfigsPath('zzscreen'));
    app(CustomPageDirectoryService::class)->forget();
    StaticConfigHelper::flushRuntimeCaches();
});

it('serves a page of the own account to everybody signed in, in the profile area', function (): void {
    $this->get(route('zz.my-corner'))
        ->assertOk()
        ->assertInertia(fn(Assert $page) => $page
            ->component('zzscreen/ZzMyCorner')
            ->where('name', $this->user->name)
            ->has('custom.tools.rename'));

    expect(TenantHelper::getSelectedApp())->toBe(TenantHelper::PROFILE_APP);

    $this->postJson(route('zz.my-corner.tool', ['tool' => 'rename']), ['name' => 'Grace'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Grace')
        ->assertJsonPath('flash.message', 'Renamed.');

    expect($this->user->fresh()->name)->toBe('Grace');
});

it('opens to an administrator who is signed in as the person', function (): void {
    $this->withSession(['impersonating_from' => 999]);

    $this->get(route('zz.my-corner'))->assertOk();
    $this->postJson(route('zz.my-corner.tool', ['tool' => 'rename']), ['name' => 'Grace'])->assertOk();

    expect($this->user->fresh()->name)->toBe('Grace');
});

it('refuses a writing tool without `requires:` on a page of members', function (): void {
    File::put(appConfigsPath('zzscreen/custom/zz-my-corner.yml'), Yaml::dump(['access' => 'members', 'channels' => ['screen']]));
    StaticConfigHelper::flushRuntimeCaches();

    $this->get(route('zz.my-corner'))
        ->assertOk()
        ->assertInertia(fn(Assert $page) => $page
            ->missing('custom.tools.rename')
            ->has('custom.tools.renameGranted'));

    $this->postJson(route('zz.my-corner.tool', ['tool' => 'rename']), ['name' => 'Anyone'])->assertForbidden();

    expect($this->user->fresh()->name)->not->toBe('Anyone');

    $this->postJson(route('zz.my-corner.tool', ['tool' => 'rename_granted']), ['name' => 'Granted'])->assertOk();

    expect($this->user->fresh()->name)->toBe('Granted');
});

it('takes no apps next to `access: profile`', function (): void {
    expect(ScreenAccess::problem(['access' => 'profile', 'apps' => ['ZZPROFILE']])['message'])->toContain('takes no `apps:`')
        ->and(ScreenAccess::of(['access' => 'profile'])?->profile)->toBeTrue();
});

it('names the key that is wrong in the rule of a screen', function (array $rule, ?string $key): void {
    expect(ScreenAccess::problem($rule)['key'] ?? null)->toBe($key);
})->with([
    'neither' => [[], 'apps'],
    'no list' => [['apps' => 'ZZAPP'], 'apps'],
    'an empty list' => [['apps' => []], 'apps'],
    'a map' => [['apps' => ['a' => 'ZZAPP']], 'apps'],
    'a blank app' => [['apps' => ['ZZAPP', ' ']], 'apps'],
    'an unknown access' => [['access' => 'everybody'], 'access'],
    'apps' => [['apps' => ['ZZAPP']], null],
    'members' => [['access' => 'members'], null],
    'admins of an app' => [['apps' => ['ZZAPP'], 'access' => 'admin'], null],
]);
