<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Noerd\Contracts\DynamicNavigationProviderContract;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdTenant;
use Noerd\Services\DynamicNavigationRegistryService;
use Noerd\Tests\TestCase;
use Symfony\Component\Yaml\Yaml;

uses(TestCase::class, RefreshDatabase::class);

/**
 * @param  list<array<string, mixed>>  $blocks
 * @return list<array<string, mixed>>
 */
function zzNavigationOf(array $blocks): array
{
    File::ensureDirectoryExists(appConfigsPath('zzconfig'));
    File::put(appConfigsPath('zzconfig/navigation.yml'), Yaml::dump(['blocks' => $blocks], 10, 2));
    TenantHelper::setSelectedApp('ZZCONFIG');

    return StaticConfigHelper::getNavigationStructure();
}

afterEach(fn() => File::deleteDirectory(appConfigsPath('zzconfig')));

describe('navigation', function (): void {
    it('fills a block from its source and leaves one with an unknown source empty', function (): void {
        app(DynamicNavigationRegistryService::class)->register(new class implements DynamicNavigationProviderContract {
            public function type(): string
            {
                return 'zz-source';
            }

            public function items(): array
            {
                return [['title' => 'Zz One', 'url' => '/zz-one']];
            }
        });

        expect(zzNavigationOf([['title' => 'Zz Known', 'source' => 'zz-source'], ['title' => 'Zz Unknown', 'source' => 'zz-none']]))->toBe([
            ['title' => 'Zz Known', 'entries' => [['title' => 'Zz One', 'url' => '/zz-one']]],
            ['title' => 'Zz Unknown', 'entries' => []],
        ]);
    });

    it('leaves out an entry whose route does not exist', function (): void {
        Route::get('zz-registered', fn() => '')->name('zz.registered');
        Route::getRoutes()->refreshNameLookups();
        $registered = ['title' => 'Registered', 'route' => 'zz.registered'];
        $address = ['title' => 'Address', 'url' => '/somewhere'];

        expect(zzNavigationOf([['title' => 'Zz', 'entries' => [$registered, ['title' => 'Stale', 'route' => 'zz.none'], $address]]]))
            ->toBe([['title' => 'Zz', 'entries' => [$registered, $address]]]);
    });

    it('has none without a selected app and for an app without the file', function (): void {
        expect(StaticConfigHelper::getNavigationStructure())->toBeNull();

        TenantHelper::setSelectedApp('ZZNONE');

        expect(StaticConfigHelper::getNavigationStructure())->toBeNull();
    });
});

describe('caches', function (): void {
    beforeEach(function (): void {
        $this->yamlPath = writeScreenYaml('zzconfig::zz-things-list', ['title' => 'Zz One']);
    });

    it('reads the apps of the tenant once per request', function (): void {
        TenantHelper::setSelectedTenantId(NoerdTenant::factory()->create()->id);
        $countQueries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            StaticConfigHelper::getListViews('zzconfig::zz-things-list');

            return count(DB::getQueryLog());
        };

        expect($countQueries())->toBeGreaterThan(0)
            ->and($countQueries())->toBe(0);
    });

    it('sees a YAML file changed in the same process', function (): void {
        expect(StaticConfigHelper::getListConfig('zzconfig::zz-things-list')['title'])->toBe('Zz One');

        writeScreenYaml('zzconfig::zz-things-list', ['title' => 'Zz Two']);
        touch($this->yamlPath, time() + 2);
        clearstatcache(true, $this->yamlPath);

        expect(StaticConfigHelper::getListConfig('zzconfig::zz-things-list')['title'])->toBe('Zz Two');
    });

    it('finds a YAML file written after a failed lookup', function (): void {
        expect(StaticConfigHelper::getListConfig('zzconfig::zz-late-list'))->toBe([]);

        writeScreenYaml('zzconfig::zz-late-list', ['title' => 'Zz Late']);

        expect(StaticConfigHelper::getListConfig('zzconfig::zz-late-list')['title'])->toBe('Zz Late');
    });
});
