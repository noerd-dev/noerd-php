<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Noerd\Contracts\LayoutOverridesContract;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdTenant;
use Noerd\Tests\TestCase;

uses(TestCase::class);

final class ZzRecordingLayoutOverrides implements LayoutOverridesContract
{
    /** @var list<array{string, string, string|null}> */
    public array $calls = [];

    public function apply(string $viewType, string $component, array $config, ?string $modelClass = null): array
    {
        $this->calls[] = [$viewType, $component, $modelClass];

        return $config;
    }

    public function listViews(string $component): array
    {
        return [];
    }

    public function filterListViews(string $component, array $views): array
    {
        return $views;
    }
}

beforeEach(function (): void {
    $this->layoutOverrides = new ZzRecordingLayoutOverrides();
    app()->instance(LayoutOverridesContract::class, $this->layoutOverrides);
    TenantHelper::setSelectedApp('ZZOVERRIDES');

    writeScreenYaml('zzoverrides::zz-widgets-list');
    writeScreenYaml('zzoverrides::zz-widget-detail', ['fields' => [['field' => 'zz_own']]], 'detail');
    writeScreenYaml('zzoverrides::zz-widget-dialog', [], 'dialog');
});

afterEach(fn() => File::deleteDirectory(appConfigsPath('zzoverrides')));

it('keys a layout override by the name of the YAML', function (string $method, string $component, string $viewType, string $key): void {
    StaticConfigHelper::{$method}($component);

    expect($this->layoutOverrides->calls)->toBe([[$viewType, $key, null]]);
})->with([
    'a list without its app' => ['getListConfig', 'zz-widgets-list', 'list', 'zz-widgets-list'],
    'a list with its app' => ['getListConfig', 'zzoverrides::zz-widgets-list', 'list', 'zz-widgets-list'],
    'a list with a folder' => ['getListConfig', 'zzoverrides::zz-folder.zz-widgets-list', 'list', 'zz-widgets-list'],
    'a form' => ['getComponentFields', 'zzoverrides::zz-widget-detail', 'detail', 'zz-widget-detail'],
    'a dialog' => ['getDialogFields', 'zzoverrides::zz-widget-dialog', 'detail', 'zz-widget-dialog'],
]);

it('hands a layout override the model of the caller', function (string $method, string $component): void {
    StaticConfigHelper::{$method}($component, NoerdTenant::class);

    expect(array_column($this->layoutOverrides->calls, 2))->toBe([NoerdTenant::class]);
})->with([
    'a list' => ['getListConfig', 'zz-widgets-list'],
    'a form' => ['getComponentFields', 'zz-widget-detail'],
]);

it('drops a field with an unsafe name that a layout override adds', function (): void {
    app()->forgetInstance(LayoutOverridesContract::class);
    fakeScreenLayout('zzoverrides::zz-widget-detail', fn(array $config): array => [
        ...$config,
        'fields' => [...$config['fields'], ['field' => 'foo();alert(document.cookie)//'], ['field' => 'zz_safe']],
    ]);

    expect(array_column(StaticConfigHelper::getComponentFields('zz-widget-detail')['fields'], 'field'))->toBe(['zz_own', 'zz_safe']);
});
