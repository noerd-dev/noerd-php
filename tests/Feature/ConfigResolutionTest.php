<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Helpers\TenantHelper;
use Noerd\Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    foreach (['zzalpha', 'zzbeta'] as $app) {
        writeScreenYaml("{$app}::zz-things-list", ['title' => "List of {$app}"]);
        writeScreenYaml("{$app}::zz-thing-detail", ['title' => "Form of {$app}"], 'detail');
    }

    $this->projectPath = base_path();
    $this->otherProjectPath = base_path('zz-other-project');
});

afterEach(function (): void {
    app()->setBasePath($this->projectPath);
    File::deleteDirectory($this->otherProjectPath);
    File::deleteDirectory(appConfigsPath('zzalpha'));
    File::deleteDirectory(appConfigsPath('zzbeta'));
});

it('reads the YAML of the selected app for a component without a namespace', function (string $app): void {
    TenantHelper::setSelectedApp(mb_strtoupper($app));

    expect(StaticConfigHelper::getListConfig('zz-things-list')['title'])->toBe("List of {$app}")
        ->and(StaticConfigHelper::getComponentFields('zz-thing-detail')['title'])->toBe("Form of {$app}");
})->with(['zzalpha', 'zzbeta']);

it('reads the YAML of the app a component names, whatever app is selected', function (): void {
    TenantHelper::setSelectedApp('ZZALPHA');

    expect(StaticConfigHelper::getListConfig('zzbeta::zz-things-list')['title'])->toBe('List of zzbeta')
        ->and(StaticConfigHelper::getComponentFields('zzbeta::zz-thing-detail')['title'])->toBe('Form of zzbeta');
});

it('finds no YAML of another app for a component without a namespace', function (): void {
    TenantHelper::setSelectedApp('ZZGAMMA');

    expect(StaticConfigHelper::getListConfig('zz-things-list'))->toBe([])
        ->and(StaticConfigHelper::getComponentFields('zz-thing-detail'))->toBe([]);
});

it('reads a missing YAML as empty and logs its path', function (string $method, string $path): void {
    Log::spy();

    expect(StaticConfigHelper::{$method}('zzalpha::zz-none'))->toBe([]);

    Log::shouldHaveReceived('warning')->once()->with("Config file not found: {$path} (app: zzalpha)");
})->with([
    'a list' => ['getListConfig', 'lists/zz-none.yml'],
    'a form' => ['getComponentFields', 'details/zz-none.yml'],
    'a dialog' => ['getDialogFields', 'dialogs/zz-none.yml'],
    'settings' => ['getSettingsFields', 'settings/zz-none.yml'],
]);

it('reads the YAML of a module until the project has a copy, which counts whole', function (): void {
    expect(StaticConfigHelper::moduleSourcePathsForApp('zzapp'))->toBe([]);

    $moduleFolder = "{$this->otherProjectPath}/app-modules/zz-module/app-configs/zzapp";
    File::ensureDirectoryExists("{$moduleFolder}/lists");
    putScreenYaml("{$moduleFolder}/lists/zz-things-list.yml", "title: Module\ndescription: Of the module\n");
    app()->setBasePath($this->otherProjectPath);

    expect(StaticConfigHelper::moduleSourcePathsForApp('zzapp'))->toBe([$moduleFolder])
        ->and(StaticConfigHelper::getListConfig('zzapp::zz-things-list')['title'])->toBe('Module');

    File::ensureDirectoryExists("{$this->otherProjectPath}/app-configs/zzapp/lists");
    putScreenYaml("{$this->otherProjectPath}/app-configs/zzapp/lists/zz-things-list.yml", "title: Project\n");

    expect(StaticConfigHelper::getListConfig('zzapp::zz-things-list'))->toHaveKey('title', 'Project')->not->toHaveKey('description');
});
