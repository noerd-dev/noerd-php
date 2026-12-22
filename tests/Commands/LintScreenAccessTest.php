<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Lint\ScreenAccessLinter;
use Noerd\Resources\Core\NoerdLanguageResource;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Tests\Support\ResourceNamespace;
use Noerd\Tests\TestCase;

uses(TestCase::class);

/**
 * @return list<string>
 */
function zzScreenAccessIssues(): array
{
    return collect(app(ScreenAccessLinter::class)->lint())
        ->filter(fn(array $issue): bool => str_contains($issue['file'] . $issue['message'], 'zz'))
        ->pluck('location')
        ->values()
        ->all();
}

beforeEach(function (): void {
    writeScreenYaml('zzlintowner::zz-lint-things-list', ['apps' => ['ZZLINTOWNER']]);
    $namespace = ResourceNamespace::of(['ZzLintThingResource' => [
        'extends' => NoerdLanguageResource::class,
        'list' => 'zzlintowner::zz-lint-things-list',
        'layout' => null,
    ]]);
    $this->lintResource = $namespace . '\\ZzLintThingResource';
    app(ResourceDirectory::class)->addNamespace($namespace);
    StaticConfigHelper::flushRuntimeCaches();
});

afterEach(function (): void {
    File::deleteDirectory(appConfigsPath('zzlintowner'));
    File::deleteDirectory(appConfigsPath('zzlintother'));
    app(ResourceDirectory::class)->forget();
    StaticConfigHelper::flushRuntimeCaches();
});

it('finds nothing while the YAML alone says who may use a screen', function (): void {
    Route::middleware(['web', 'noerd'])->group(fn() => Route::noerd('zz-lint-things', $this->lintResource));

    expect(zzScreenAccessIssues())->toBe([]);
});

it('reports a page behind a route middleware that decides who may use it', function (string $middleware): void {
    Route::middleware(['web', 'noerd', $middleware])->group(fn() => Route::noerd('zz-lint-things', $this->lintResource));

    expect(zzScreenAccessIssues())->toBe(['middleware']);
})->with([
    'the access of an app' => ['noerd.app:zzlintowner'],
    'the setup' => ['noerd.setup'],
]);

it('reports a copy in the folder of an app that does not own the screen', function (): void {
    writeScreenYaml('zzlintother::zz-lint-things-list', ['apps' => ['ZZLINTOWNER']]);

    expect(zzScreenAccessIssues())->toBe(['file']);
});
