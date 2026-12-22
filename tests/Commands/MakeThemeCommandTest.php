<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Noerd\Services\ThemeRegistryService;
use Noerd\Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    $this->originalBasePath = $this->app->basePath();
    $this->hostPath = storage_path('framework/testing/zz-make-theme');
    File::deleteDirectory($this->hostPath);

    $default = $this->hostPath . '/node_modules/@noerd/react/fields/themes/default';
    File::ensureDirectoryExists($default);
    File::put($default . '/theme.yml', "label: Default\ngridClasses: 'pt-4 gap-6'\nnumbersRows: false\n");
    File::put($default . '/look.tsx', implode("\n", [
        "import type { ThemeLook } from '../../../components/detail/elements'",
        "import { StackedRow } from '../../../components/detail/rows'",
        '',
        "export const look: ThemeLook = { Row: StackedRow, input: 'rounded' }",
        '',
    ]));
    File::put($default . '/checkbox.tsx', "export default function Checkbox() {\n    return <input type=\"checkbox\" />\n}\n");

    $this->app->setBasePath($this->hostPath);
});

afterEach(function (): void {
    $this->app->setBasePath($this->originalBasePath);
    File::deleteDirectory($this->hostPath);
});

it('copies the default theme into the folder of the project, where frontend and server find it', function (): void {
    expect(Artisan::call('noerd:make-theme', ['name' => 'zz-scaffold']))->toBe(0);

    $theme = $this->hostPath . '/resources/js/noerd/fields/themes/zz-scaffold';

    expect(File::get($theme . '/theme.yml'))->toContain('label: Zz Scaffold')->toContain("gridClasses: 'pt-4 gap-6'")
        ->and(File::get($theme . '/look.tsx'))
        ->toContain("from '@noerd/react/components/detail/elements'")
        ->toContain("from '@noerd/react/components/detail/rows'")
        ->not->toContain('../../../')
        ->and(array_map(basename(...), File::files($theme)))->toEqualCanonicalizing(['theme.yml', 'look.tsx'])
        ->and(Artisan::output())->toContain("registerPath(base_path('resources/js/noerd/fields/themes'), 100)");

    $themeRegistryService = new ThemeRegistryService();
    $themeRegistryService->registerPath(dirname($theme), 100);

    expect($themeRegistryService->get('zz-scaffold')->label)->toBe('Zz Scaffold');
});

it('creates the theme of a module below its frontend folder and names both registrations', function (): void {
    File::ensureDirectoryExists($this->hostPath . '/app-modules/zzthememod');

    expect(Artisan::call('noerd:make-theme', ['name' => 'zz-scaffold', '--module' => 'zzthememod']))->toBe(0)
        ->and(File::exists($this->hostPath . '/app-modules/zzthememod/resources/js/fields/themes/zz-scaffold/theme.yml'))->toBeTrue()
        ->and(File::isDirectory($this->hostPath . '/resources'))->toBeFalse()
        ->and(Artisan::output())
        ->toContain("registerPath(__DIR__ . '/../../resources/js/fields/themes')")
        ->toContain("api.fields.registerGlob(import.meta.glob('./fields/themes/**/*.tsx'), { prefix: 'noerd' })");
});

it('refuses to overwrite an existing theme folder', function (): void {
    File::ensureDirectoryExists($this->hostPath . '/resources/js/noerd/fields/themes/zz-scaffold');

    $this->artisan('noerd:make-theme zz-scaffold')->expectsOutputToContain('Theme folder already exists')->assertFailed();
});

it('rejects an invalid theme name', function (): void {
    $this->artisan('noerd:make-theme "Ödes_Theme!"')->assertFailed();

    expect(File::isDirectory($this->hostPath . '/resources'))->toBeFalse();
});

it('refuses a module that does not exist', function (): void {
    $this->artisan('noerd:make-theme', ['name' => 'zz-scaffold', '--module' => 'zz-nowhere'])->expectsOutputToContain('does not exist')->assertFailed();
});

it('says what is missing when the frontend package is not installed', function (): void {
    File::deleteDirectory($this->hostPath . '/node_modules');

    $this->artisan('noerd:make-theme zz-scaffold')->expectsOutputToContain('The default theme was not found')->assertFailed();

    expect(File::isDirectory($this->hostPath . '/resources'))->toBeFalse();
});
