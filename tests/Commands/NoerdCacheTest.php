<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Illuminate\Support\ServiceProvider;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Helpers\YamlCache;
use Noerd\Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    $this->project = base_path();
    $this->modulePath = base_path('app-modules/zz-cache');
    $this->listPath = writeScreenYaml('zzcache::zz-cached-list', ['title' => 'Cached', 'columns' => [['field' => 'name']]]);
    writeScreenYaml('zzcache::zz-cached-list--cards', ['title' => 'Cards', 'columns' => [['field' => 'name']]]);
});

afterEach(function (): void {
    app()->setBasePath($this->project);
    File::delete(YamlCache::path());
    File::deleteDirectory(appConfigsPath('zzcache'));
    File::deleteDirectory($this->modulePath);
    $this->artisan('noerd:clear');
    StaticConfigHelper::flushRuntimeCaches();
});

it('reads the app configs from the cache until noerd:clear', function (): void {
    $this->artisan('noerd:cache')->assertSuccessful()->run();

    File::put($this->listPath, "title: Changed\ncolumns:\n  - field: name\n");
    StaticConfigHelper::flushRuntimeCaches();

    expect(StaticConfigHelper::parseYamlFile($this->listPath)['title'])->toBe('Cached')
        ->and(StaticConfigHelper::resolveConfigPath('zzcache', 'list', 'zz-cached-list'))->toBe($this->listPath)
        ->and(array_keys(StaticConfigHelper::getListViews('zz-cached-list', 'zzcache')))->toContain('cards');

    $this->artisan('noerd:clear')->assertSuccessful()->run();
    StaticConfigHelper::flushRuntimeCaches();

    expect(File::exists(YamlCache::path()))->toBeFalse()
        ->and(StaticConfigHelper::parseYamlFile($this->listPath)['title'])->toBe('Changed');
});

it('writes a cache a project in another folder can read', function (): void {
    $file = 'app-modules/zz-cache/app-configs/zzcache/lists/zz-shipped-list.yml';
    File::ensureDirectoryExists(dirname(base_path($file)));
    File::put(base_path($file), "title: Shipped\n");
    $this->artisan('noerd:cache')->assertSuccessful()->run();

    $bootstrap = app()->bootstrapPath();
    app()->setBasePath('/zz-release-2');
    app()->useBootstrapPath($bootstrap);

    expect(YamlCache::get("/zz-release-2/{$file}"))->toBe(['title' => 'Shipped'])
        ->and(YamlCache::filesStartingWith('/zz-release-2/' . dirname($file), 'zz-shipped'))->toBe(["/zz-release-2/{$file}"]);
});

it('ignores the cache of the project in a test that did not write it', function (): void {
    File::put(YamlCache::path(), '<?php return ' . var_export(['files' => [$this->listPath => ['title' => 'Project']], 'modules' => []], true) . ';');
    YamlCache::forget();

    expect(StaticConfigHelper::parseYamlFile($this->listPath)['title'])->toBe('Cached');
});

it('is run by optimize and optimize:clear', function (): void {
    expect(ServiceProvider::$optimizeCommands['noerd'] ?? null)->toBe('noerd:cache')
        ->and(ServiceProvider::$optimizeClearCommands['noerd'] ?? null)->toBe('noerd:clear');
});
