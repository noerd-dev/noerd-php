<?php

declare(strict_types=1);

use Illuminate\Foundation\Vite;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Noerd\Helpers\PageAsset;
use Noerd\Tests\TestCase;

uses(TestCase::class);

/**
 * A manifest as Vite writes it, with further page chunks.
 *
 * @param  array<string, string>  $pages  source path => built file
 * @return array<string, array{file: string, isEntry?: bool, isDynamicEntry?: bool}>
 */
function zzPageManifest(array $pages = []): array
{
    return [
        'resources/js/noerd/app.tsx' => ['file' => 'assets/app.js', 'isEntry' => true],
        '../zz-react/pages/noerd/auth/ZzLogin.tsx' => ['file' => 'assets/ZzLogin.js', 'isDynamicEntry' => true],
        'node_modules/@noerd/react/pages/noerd/ZzApps.tsx' => ['file' => 'assets/ZzApps.js', 'isDynamicEntry' => true],
        'app-modules/zz-things/resources/js/pages/ZzThingsList.tsx' => ['file' => 'assets/ZzThingsList.js', 'isDynamicEntry' => true],
        'vendor/noerd/zz-a/resources/js/pages/ZzSettings.tsx' => ['file' => 'assets/ZzSettingsA.js', 'isDynamicEntry' => true],
        'vendor/noerd/zz-b/resources/js/pages/ZzSettings.tsx' => ['file' => 'assets/ZzSettingsB.js', 'isDynamicEntry' => true],
        '_ZzShared.js' => ['file' => 'assets/ZzShared.js'],
        ...array_map(fn(string $file): array => ['file' => $file, 'isDynamicEntry' => true], $pages),
    ];
}

beforeEach(function (): void {
    $this->buildFolder = 'zz-page-asset-build';
    $this->build = function (array $manifest): void {
        File::ensureDirectoryExists(public_path($this->buildFolder));
        File::put(public_path($this->buildFolder . '/manifest.json'), json_encode($manifest));
    };
});

afterEach(function (): void {
    File::deleteDirectory(public_path($this->buildFolder));
    PageAsset::flush();
});

it('finds the chunk of a core page wherever @noerd/react lies', function (): void {
    expect(PageAsset::resolve('noerd/auth/ZzLogin', zzPageManifest()))->toBe('../zz-react/pages/noerd/auth/ZzLogin.tsx')
        ->and(PageAsset::resolve('noerd/ZzApps', zzPageManifest()))->toBe('node_modules/@noerd/react/pages/noerd/ZzApps.tsx');
});

it('finds the chunk of a module page by the name after its module prefix', function (): void {
    expect(PageAsset::resolve('zz-things/ZzThingsList', zzPageManifest()))
        ->toBe('app-modules/zz-things/resources/js/pages/ZzThingsList.tsx');
});

it('finds the chunk of a module page kept in the folder of its app', function (): void {
    $page = 'app-modules/zz-things/resources/js/pages/portal/ZzHome.tsx';
    $manifest = zzPageManifest([$page => 'assets/ZzHome.js']);

    expect(PageAsset::resolve('zz-portal/ZzHome', $manifest))->toBe($page)
        ->and(PageAsset::resolve('zz-backend/ZzHome', $manifest))->toBeNull();
});

it('lets the host page win over a module page and a core page of the same name', function (): void {
    $manifest = zzPageManifest([
        'resources/js/noerd/pages/zz-things/ZzThingsList.tsx' => 'assets/HostList.js',
        'resources/js/noerd/pages/noerd/auth/ZzLogin.tsx' => 'assets/HostLogin.js',
    ]);

    expect(PageAsset::resolve('zz-things/ZzThingsList', $manifest))->toBe('resources/js/noerd/pages/zz-things/ZzThingsList.tsx')
        ->and(PageAsset::resolve('noerd/auth/ZzLogin', $manifest))->toBe('resources/js/noerd/pages/noerd/auth/ZzLogin.tsx');
});

it('takes no page of the frontend of the host application itself for a noerd page', function (): void {
    $manifest = zzPageManifest([
        'resources/js/pages/zz-things/ZzThingsList.tsx' => 'assets/AppList.js',
        'resources/js/pages/ZzThingsList.tsx' => 'assets/AppThings.js',
        'resources/js/pages/ZzReport.tsx' => 'assets/AppReport.js',
        'resources/js/pages/noerd/auth/ZzLogin.tsx' => 'assets/AppLogin.js',
    ]);

    expect(PageAsset::resolve('zz-things/ZzThingsList', $manifest))->toBe('app-modules/zz-things/resources/js/pages/ZzThingsList.tsx')
        ->and(PageAsset::resolve('zz-things/ZzReport', $manifest))->toBeNull()
        ->and(PageAsset::resolve('noerd/auth/ZzLogin', $manifest))->toBe('../zz-react/pages/noerd/auth/ZzLogin.tsx');
});

it('preloads the generic page of the kind for a screen without a file of its own', function (string $kind, ?string $page): void {
    ($this->build)(zzPageManifest([
        '../zz-react/pages/noerd/ResourceList.tsx' => 'assets/ResourceList.js',
        '../zz-react/pages/noerd/ResourceDetail.tsx' => 'assets/ResourceDetail.js',
        '../zz-react/pages/noerd/Dashboard.tsx' => 'assets/Dashboard.js',
    ]));

    expect(PageAsset::forPage('zz-things/ZzNoFile', $this->buildFolder, $kind))->toBe($page)
        ->and(PageAsset::forPage('zz-things/ZzThingsList', $this->buildFolder, $kind))->toBe('app-modules/zz-things/resources/js/pages/ZzThingsList.tsx');
})->with([
    'list' => ['list', '../zz-react/pages/noerd/ResourceList.tsx'],
    'detail' => ['detail', '../zz-react/pages/noerd/ResourceDetail.tsx'],
    'settings' => ['settings', '../zz-react/pages/noerd/ResourceDetail.tsx'],
    'dashboard' => ['dashboard', '../zz-react/pages/noerd/Dashboard.tsx'],
    'custom page' => ['custom', null],
]);

it('preloads nothing when two modules ship a page of the same name', function (): void {
    expect(PageAsset::resolve('zz-a/ZzSettings', zzPageManifest()))->toBeNull();
});

it('preloads nothing for an unknown page, a chunk that is no page or a name that is no path', function (string $component): void {
    expect(PageAsset::resolve($component, zzPageManifest()))->toBeNull();
})->with([
    'unknown page' => ['noerd/ZzMissing'],
    'shared chunk' => ['_ZzShared'],
    'path traversal' => ['../zz-react/pages/noerd/ZzApps'],
    'empty' => [''],
]);

it('reads the manifest of the build', function (): void {
    ($this->build)(zzPageManifest());

    expect(PageAsset::forPage('noerd/auth/ZzLogin', $this->buildFolder))->toBe('../zz-react/pages/noerd/auth/ZzLogin.tsx')
        ->and(PageAsset::forPage(null, $this->buildFolder))->toBeNull()
        ->and(PageAsset::forPage('noerd/auth/ZzLogin', 'zz-no-build'))->toBeNull();
});

it('preloads nothing while the dev server runs', function (): void {
    ($this->build)(zzPageManifest());
    $this->mock(Vite::class)->shouldReceive('isRunningHot')->andReturnTrue();

    expect(PageAsset::forPage('noerd/auth/ZzLogin', $this->buildFolder))->toBeNull();
});

it('sends the preloaded assets of every noerd page as Link headers', function (string $group): void {
    expect(Route::getMiddlewareGroups()[$group])->toContain(AddLinkHeadersForPreloadedAssets::class);
})->with(['noerd', 'noerd-auth', 'noerd-guest']);
