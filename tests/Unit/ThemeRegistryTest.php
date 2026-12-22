<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Noerd\Services\ThemeRegistryService;
use Noerd\Tests\TestCase;
use Symfony\Component\Yaml\Yaml;

uses(TestCase::class);

function zzThemeFolder(string $path, array $theme): void
{
    File::ensureDirectoryExists($path);
    File::put("{$path}/theme.yml", Yaml::dump($theme));
}

beforeEach(function (): void {
    $this->themesRoot = storage_path('framework/testing/zz-themes');
    File::deleteDirectory($this->themesRoot);
    $this->themeRegistryService = app(ThemeRegistryService::class);
});

afterEach(function (): void {
    File::deleteDirectory($this->themesRoot);
});

it('knows the themes of the frontend package', function (): void {
    expect($this->themeRegistryService->has('default'))->toBeTrue()
        ->and($this->themeRegistryService->has('compact'))->toBeTrue()
        ->and($this->themeRegistryService->get('numbered')->numbersRows)->toBeTrue();
});

it('falls back to the default theme for an unknown or missing name', function (?string $name): void {
    expect($this->themeRegistryService->get($name)->name)->toBe('default');
})->with(['unknown' => ['zz-nowhere'], 'missing' => [null]]);

it('discovers a theme folder registered at runtime', function (): void {
    zzThemeFolder("{$this->themesRoot}/zz-client", ['label' => 'Zz Client', 'numbersRows' => true]);

    $this->themeRegistryService->registerPath($this->themesRoot);

    expect($this->themeRegistryService->get('zz-client'))
        ->name->toBe('zz-client')
        ->label->toBe('Zz Client')
        ->numbersRows->toBeTrue()
        ->fullWidthRows->toBeFalse();
});

it('lets the root with the higher priority win a name, whatever the order of registration', function (): void {
    zzThemeFolder("{$this->themesRoot}/low/zz-shared", ['label' => 'Low']);
    zzThemeFolder("{$this->themesRoot}/high/zz-shared", ['label' => 'High']);

    $this->themeRegistryService->registerPath("{$this->themesRoot}/low", priority: 10);
    $this->themeRegistryService->registerPath("{$this->themesRoot}/high", priority: 90);

    expect($this->themeRegistryService->get('zz-shared')->label)->toBe('High');
});

it('lets a theme of the project replace the one of the package', function (): void {
    zzThemeFolder("{$this->themesRoot}/compact", ['label' => 'Project Compact']);

    $this->themeRegistryService->registerPath($this->themesRoot, priority: 100);

    expect($this->themeRegistryService->get('compact')->label)->toBe('Project Compact');
});

it('ignores a folder without a theme.yml and a root that does not exist', function (): void {
    File::ensureDirectoryExists("{$this->themesRoot}/zz-no-theme");

    $this->themeRegistryService->registerPath($this->themesRoot);
    $this->themeRegistryService->registerPath("{$this->themesRoot}/zz-nowhere");

    expect($this->themeRegistryService->has('zz-no-theme'))->toBeFalse()
        ->and($this->themeRegistryService->has('default'))->toBeTrue();
});

it('finds a theme folder written after the first read once the cache is cleared', function (): void {
    $this->themeRegistryService->registerPath($this->themesRoot);

    expect($this->themeRegistryService->has('zz-latecomer'))->toBeFalse();

    zzThemeFolder("{$this->themesRoot}/zz-latecomer", ['label' => 'Late']);
    $this->themeRegistryService->clearCache();

    expect($this->themeRegistryService->has('zz-latecomer'))->toBeTrue();
});
