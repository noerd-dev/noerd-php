<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Noerd\Models\NoerdApp;
use Noerd\Tests\Support\UsesThrowawayProject;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, UsesThrowawayProject::class);

beforeEach(function (): void {
    $this->startThrowawayProject();
});

it('registers an active app that opens with a dashboard of its own', function (): void {
    $this->artisan('noerd:make-app', ['--title' => 'Zz Stock', '--name' => 'ZZ_STOCK', '--icon' => 'box'])
        ->expectsOutputToContain('noerd:assign-apps-to-tenant --tenant=all --apps=ZZ-STOCK --migration')
        ->assertSuccessful()
        ->run();

    expect(NoerdApp::query()->where('name', 'ZZ-STOCK')->sole()->only(['title', 'icon', 'route', 'is_active']))
        ->toBe(['title' => 'Zz Stock', 'icon' => 'lucide:box', 'route' => 'zz-stock', 'is_active' => true])
        ->and(app_path('Dashboards/ZzStockDashboard.php'))->toBeFile()
        ->and(File::get(appConfigsPath('zz-stock/dashboards/zz-stock-dashboard.yml')))->toContain("title: 'Zz Stock'")
        ->and(File::get(appConfigsPath('zz-stock/navigation.yml')))->toContain('route: zz-stock')
        ->and(File::get(base_path('routes/web.php')))->toContain("Route::noerd('zz-stock', ZzStockDashboard::class);");
});

it('writes a migration that registers the app once wherever it runs', function (): void {
    $this->artisan('noerd:make-app', ['--title' => 'Zz Stock', '--name' => 'ZZ_STOCK', '--icon' => 'box', '--route' => 'zz.index'])->assertSuccessful()->run();

    $migration = database_path('migrations/9000_01_01_000000_add_zz-stock_tenant_app.php');

    expect(DB::table('migrations')->where('migration', basename($migration, '.php'))->exists())->toBeFalse();

    NoerdApp::query()->where('name', 'ZZ-STOCK')->delete();
    (require $migration)->up();
    (require $migration)->up();

    expect(NoerdApp::query()->where('name', 'ZZ-STOCK')->sole()->route)->toBe('zz.index');
});

it('points the app at an existing route without a dashboard', function (): void {
    $this->artisan('noerd:make-app', ['--title' => 'Zz Stock', '--name' => 'ZZ_STOCK', '--icon' => 'box', '--route' => 'zz.index'])->assertSuccessful()->run();

    expect(NoerdApp::query()->where('name', 'ZZ-STOCK')->sole()->route)->toBe('zz.index')
        ->and(app_path('Dashboards'))->not->toBeDirectory()
        ->and(appConfigsPath('zz-stock'))->not->toBeDirectory();
});

it('names the app in capitals and hyphens', function (string $name, string $expected): void {
    $this->artisan('noerd:make-app', ['--title' => 'Zz Stock', '--name' => $name, '--icon' => 'box', '--route' => 'zz.index'])->assertSuccessful()->run();

    expect(NoerdApp::query()->where('name', $expected)->exists())->toBeTrue();
})->with([
    'spaces' => [' zz  stock ', 'ZZ-STOCK'],
    'underscores' => ['ZZ_STOCK_LIST', 'ZZ-STOCK-LIST'],
    'hyphens and digits' => ['zz-stock2', 'ZZ-STOCK2'],
]);

it('refuses input that makes no app', function (array $options, string $error): void {
    $this->artisan('noerd:make-app', ['--title' => 'Zz Stock', '--name' => 'ZZ_STOCK', '--icon' => 'box', ...$options])
        ->expectsOutputToContain($error)
        ->assertFailed()
        ->run();

    expect(NoerdApp::query()->where('title', 'Zz Stock')->exists())->toBeFalse()
        ->and(File::allFiles(database_path('migrations')))->toBe([]);
})->with([
    'an empty title' => [['--title' => ''], 'All fields (title, name, icon) are required.'],
    'an empty name' => [['--name' => ''], 'All fields (title, name, icon) are required.'],
    'an empty icon' => [['--icon' => ''], 'All fields (title, name, icon) are required.'],
    'a special character in the name' => [['--name' => 'ZZ-STOCK!'], 'App name must start with a letter'],
    'a leading digit in the name' => [['--name' => '2STOCK'], 'App name must start with a letter'],
]);

it('refuses the name of an existing app', function (): void {
    NoerdApp::factory()->create(['name' => 'ZZ-STOCK']);

    $this->artisan('noerd:make-app', ['--title' => 'Zz Stock', '--name' => 'ZZ_STOCK', '--icon' => 'box'])
        ->expectsOutput("App with name 'ZZ-STOCK' already exists.")
        ->assertFailed()
        ->run();

    expect(NoerdApp::query()->where('name', 'ZZ-STOCK')->count())->toBe(1)
        ->and(app_path('Dashboards'))->not->toBeDirectory();
});
