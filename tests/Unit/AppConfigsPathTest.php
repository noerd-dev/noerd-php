<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Noerd\Helpers\AppConfigsPath;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    $this->state = (new ReflectionProperty(AppConfigsPath::class, 'testing'))->getValue();
    $this->copy = storage_path('framework/testing/zz-app-configs-' . getmypid());
    $this->projectQuickMenu = base_path('app-configs/quick-menu.yml');
    $this->projectQuickMenuBefore = File::exists($this->projectQuickMenu) ? File::get($this->projectQuickMenu) : null;

    File::put($this->projectQuickMenu, "buttons:\n  - key: zz.project-only\n");
    AppConfigsPath::useForTesting(base_path(), $this->copy);
    StaticConfigHelper::flushRuntimeCaches();
});

afterEach(function (): void {
    (new ReflectionProperty(AppConfigsPath::class, 'testing'))->setValue(null, $this->state);
    File::deleteDirectory($this->copy);
    File::deleteDirectory(base_path('app-configs/zz-project-app'));
    File::delete(base_path('app-configs/setup/zz-project-change.yml'));
    $this->projectQuickMenuBefore === null ? File::delete($this->projectQuickMenu) : File::put($this->projectQuickMenu, $this->projectQuickMenuBefore);
    StaticConfigHelper::flushRuntimeCaches();
});

it('reads a fresh copy of the shipped configs, never the project copy', function (): void {
    expect(AppConfigsPath::absolute())->toBe($this->copy)
        ->and(AppConfigsPath::absolute('setup/navigation.yml'))->toBeFile()
        ->and(AppConfigsPath::absolute('quick-menu.yml'))->not->toBeFile();
});

it('takes the apps of the project itself, but no project change of a shipped app', function (): void {
    File::ensureDirectoryExists(base_path('app-configs/zz-project-app/lists'));
    File::put(base_path('app-configs/zz-project-app/lists/zz-things-list.yml'), "title: Zz Things\n");
    File::put(base_path('app-configs/setup/zz-project-change.yml'), "title: Zz\n");

    expect(AppConfigsPath::absolute('zz-project-app/lists/zz-things-list.yml'))->toBeFile()
        ->and(AppConfigsPath::absolute('setup/zz-project-change.yml'))->not->toBeFile();
});

it('writes the screens of a test into the copy, never into the project', function (): void {
    $path = writeScreenYaml('setup::zz-isolated-list', ['columns' => [['field' => 'name']]]);

    expect($path)->toStartWith($this->copy)
        ->and(base_path('app-configs/setup/lists/zz-isolated-list.yml'))->not->toBeFile();
});

it('reads the copy of the project while the base path is another project', function (): void {
    AppConfigsPath::useForTesting(sys_get_temp_dir() . '/zz-another-project', $this->copy);

    expect(AppConfigsPath::absolute())->toBe(base_path('app-configs'));
});

it('places the setup collections inside the copy', function (): void {
    expect(AppConfigsPath::setupCollections())->toBe($this->copy . '/setup/collections');
});
