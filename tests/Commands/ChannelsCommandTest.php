<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Noerd\CustomPages\CustomPage;
use Noerd\CustomPages\CustomPageTool;
use Noerd\Data\ChannelCall;
use Noerd\Enums\OutsideChannels;
use Noerd\Helpers\AccessHelper;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Resources\Operation;
use Noerd\Resources\Resource;
use Noerd\Resources\ResourceAction;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceLookup;
use Noerd\Resources\ResourceRegistry;
use Noerd\Services\ActionPermissionRegistryService;
use Noerd\Services\ChannelCatalogService;
use Noerd\Services\CustomPageDirectoryService;
use Noerd\Tests\Support\CustomSheet\CustomPages\ZzItemSheet;
use Noerd\Tests\Support\ScreenOnly\Resources\ZzScreenItemResource;
use Noerd\Tests\Support\ServesScreenItems;
use Noerd\Tests\TestCase;
use Symfony\Component\Yaml\Yaml;

uses(TestCase::class, RefreshDatabase::class, ServesScreenItems::class);

/**
 * What the command answers as JSON: its groups by key, their rows by name.
 *
 * @param  array<string, mixed>  $options
 * @return array<string, array<string, array<string, mixed>>>
 */
function zzChannelGroups(array $options = []): array
{
    expect(Artisan::call('noerd:channels', ['--json' => true, ...$options]))->toBe(0);

    return collect(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR))
        ->mapWithKeys(fn(array $group): array => [$group['group'] => array_column($group['rows'], null, 'name')])
        ->all();
}

/**
 * @param  array<string, mixed>  $options
 * @return array<string, array<string, mixed>>
 */
function zzChannelRows(array $options = []): array
{
    return zzChannelGroups(['--resource' => 'zz_screen_item', ...$options])['zz_screen_item'] ?? [];
}

/**
 * Which rows offer something on the channel.
 *
 * @param  array<string, array<string, mixed>>  $rows
 * @return list<string>
 */
function zzOffered(array $rows, string $channel): array
{
    return array_keys(array_filter($rows, fn(array $row): bool => ($row[$channel] ?? null) !== null));
}

/**
 * Name the calls of MCP the way a module serving the channel does.
 */
function zzServeMcp(): ChannelCatalogService
{
    $channelCatalogService = app(ChannelCatalogService::class);
    $channelCatalogService->name('mcp', fn(Resource $resource, Operation|ResourceAction|ResourceLookup $what): string => $what instanceof Operation ? "{$what->value}_{$resource->key()}" : $what->name);
    $channelCatalogService->nameCustom('mcp', fn(CustomPage $custom, CustomPageTool $tool): string => $custom::key() . '_' . $tool->name);

    return $channelCatalogService;
}

/**
 * A tool beside the resources that belongs to the module of its class.
 */
function zzTool(string $name, string $owner, string $description = ''): ChannelCall
{
    return new ChannelCall('mcp', $name, null, 'tool', $name, $description, owner: $owner, apps: ['zzother']);
}

beforeEach(function (): void {
    $this->user = actingAsNoerdUserForApp('ZZSCREEN');
    $this->tenantId = (int) $this->user->selected_tenant_id;
    app(ActionPermissionRegistryService::class)->register('zz_archive', 'Archive zz items');

    $this->writeItemList(['apps' => ['ZZSCREEN']]);
    $this->writeItemDetail(['apps' => ['ZZSCREEN'], 'actions' => [['label' => 'Archive', 'dialog' => 'archive_zz_item']]]);
});

describe('a resource', function (): void {
    it('is listed per step with its call on each channel, on the REST API with its records only', function (): void {
        $this->routeItems();
        zzServeMcp();

        $rows = zzChannelRows();

        expect(array_keys($rows))->toBe(['list', 'get', 'create', 'update', 'archive_zz_item'])
            ->and($rows['list'])->toMatchArray(['screen' => 'zz.items.index', 'api' => 'GET api/resources/zz_screen_items', 'mcp' => 'list_zz_screen_item'])
            ->and($rows['update'])->toMatchArray(['kind' => 'update', 'description' => 'An item keeps its parent.', 'screen' => 'zz.items.edit', 'api' => 'PUT api/resources/zz_screen_items/{id}'])
            ->and($rows['archive_zz_item'])->toMatchArray(['kind' => 'dialog', 'screen' => 'zz.items.dialog.store', 'api' => null, 'mcp' => 'archive_zz_item']);
    });

    it('follows the channels of its YAMLs', function (): void {
        $this->writeItemList(['channels' => ['screen', 'api']]);
        $this->writeItemDetail(['channels' => ['api']]);
        $this->routeItems();

        $rows = zzChannelRows();

        expect(zzOffered($rows, 'screen'))->toBe(['list'])
            ->and(zzOffered($rows, 'api'))->toBe(['list', 'get', 'create', 'update']);
    });

    it('offers nothing on the screen without a page', function (): void {
        $rows = zzChannelRows();

        expect(zzOffered($rows, 'screen'))->toBe([])
            ->and(zzOffered($rows, 'api'))->toBe(['list', 'get', 'create', 'update']);
    });

    it('is read on the route line that has its form', function (): void {
        Route::middleware('noerd')->group(fn() => Route::noerd('zz-first', ZzScreenItemResource::class)->name('zz.first')->except(['create', 'store', 'show', 'edit', 'update', 'destroy', 'changed']));
        $this->routeItems();

        $rows = zzChannelRows(['--channel' => ['screen']]);

        expect(zzOffered($rows, 'screen'))->toBe(['list', 'get', 'create', 'update', 'archive_zz_item'])
            ->and($rows['get']['screen'])->toBe('zz.items.show');
    });

    it('deletes on the screen through the bulk delete of its list when it has no form there', function (bool $bulkDelete, array $offered): void {
        ZzScreenItemResource::$operations = ['list', 'get', 'delete'];
        $this->writeItemList(['channels' => ['screen'], 'enableBulkDelete' => $bulkDelete]);
        $this->writeItemDetail(['channels' => ['mcp']]);
        $this->routeItems();

        expect(array_column(zzChannelRows(['--channel' => ['screen']]), 'screen', 'name'))->toBe($offered);
    })->with([
        'with a bulk delete' => [true, ['list' => 'zz.items.index', 'delete' => 'zz.items.bulk']],
        'without' => [false, ['list' => 'zz.items.index']],
    ]);

    it('is created on the screen by the write a page of its own posts to', function (): void {
        Route::middleware('noerd')->group(function (): void {
            Route::noerd('zz-items', ZzScreenItemResource::class)->name('zz.items')->except(['create', 'store', 'edit', 'update']);
            Route::post('zz-items', fn() => null)->name('zz.items.store');
        });
        Route::getRoutes()->refreshNameLookups();

        $rows = zzChannelRows(['--channel' => ['screen']]);

        expect($rows['create']['screen'])->toBe('zz.items.store')
            ->and($rows)->not->toHaveKey('update');
    });
});

describe('a custom page', function (): void {
    beforeEach(function (): void {
        app(ResourceDirectory::class)->addNamespace('Noerd\\Tests\\Support\\CustomSheet\\Resources');
        app(CustomPageDirectoryService::class)->forget();
        zzServeMcp();
        $this->customRows = function (array $channels, array $options = []): array {
            File::ensureDirectoryExists(appConfigsPath('zzscreen/custom'));
            File::put(appConfigsPath('zzscreen/custom/zz-item-sheet.yml'), Yaml::dump(['apps' => ['ZZSCREEN'], 'channels' => $channels]));
            Route::middleware('noerd')->group(fn() => Route::noerd('zz-items/{modelId}/sheet', ZzItemSheet::class)->name('zz.item-sheet'));
            Route::getRoutes()->refreshNameLookups();

            return zzChannelGroups($options)['custom:zz_item_sheet'] ?? [];
        };
    });

    it('is listed with its page and its tools, none on the REST API', function (): void {
        $rows = ($this->customRows)(['screen', 'api', 'mcp']);

        expect(array_keys($rows))->toBe(['page', 'copy', 'export', 'import', 'print', 'rename', 'shout'])
            ->and($rows['page'])->toMatchArray(['kind' => 'page', 'screen' => 'zz.item-sheet', 'api' => null, 'mcp' => null])
            ->and($rows['shout'])->toMatchArray(['kind' => 'tool', 'description' => 'The title in capitals.', 'screen' => 'zz.item-sheet.tool', 'api' => null, 'mcp' => 'zz_item_sheet_shout'])
            ->and($rows['print'])->toMatchArray(['screen' => 'zz.item-sheet.tool', 'api' => null, 'mcp' => null]);
    });

    it('follows the channels of its YAML', function (): void {
        $rows = ($this->customRows)(['screen']);

        expect(zzOffered($rows, 'screen'))->toContain('page', 'shout')
            ->and(zzOffered($rows, 'mcp'))->toBe([]);
    });

    it('leaves out the tools that write for a person who may only read', function (): void {
        allowOnlyReading();

        $rows = ($this->customRows)(['screen', 'mcp'], ['--user' => (string) $this->user->id]);

        expect(zzOffered($rows, 'screen'))->toBe(['page', 'export', 'print', 'shout'])
            ->and(zzOffered($rows, 'mcp'))->toBe(['export', 'shout']);
    });

    it('belongs to the app of its YAML', function (string $app, bool $listed): void {
        expect(($this->customRows)(['screen'], ['--app' => $app]) !== [])->toBe($listed);
    })->with(['its app' => ['zzscreen', true], 'another app' => ['ZZOTHER', false]]);
});

describe('a module that serves a channel', function (): void {
    afterEach(function (): void {
        File::deleteDirectory(storage_path('framework/testing/zz-modules'));
    });

    it('narrows the calls of a person, never the list for everybody', function (): void {
        $channelCatalogService = zzServeMcp();
        $channelCatalogService->restrict('mcp', fn(ChannelCall $call): bool => $call->name !== 'update');

        expect(zzOffered(zzChannelRows(['--user' => (string) $this->user->id]), 'mcp'))->toBe(['list', 'get', 'create', 'archive_zz_item'])
            ->and(zzOffered(zzChannelRows(), 'mcp'))->toBe(['list', 'get', 'create', 'update', 'archive_zz_item']);
    });

    it('is told the call of every channel somebody serves', function (): void {
        $channelCatalogService = zzServeMcp();
        $resource = app(ResourceRegistry::class)->get('zz_screen_item');

        expect($channelCatalogService->nameOf('api', $resource, Operation::List))->toBe('GET api/resources/zz_screen_items')
            ->and($channelCatalogService->nameOf('mcp', $resource, Operation::Get))->toBe('get_zz_screen_item')
            ->and($channelCatalogService->nameOf('agent', $resource, Operation::Get))->toBeNull();
    });

    it('adds tools for the person asked about, in a group of its own', function (): void {
        zzServeMcp()->extend('mcp', fn(?NoerdUser $user, ?int $tenantId): array => [zzTool('zz_tool', Str::class, "for {$user?->id} in {$tenantId}")]);

        expect(zzChannelGroups(['--channel' => ['mcp'], '--app' => 'ZZOTHER', '--user' => (string) $this->user->id]))->toBe(['tools:framework' => [
            'zz_tool' => ['name' => 'zz_tool', 'kind' => 'tool', 'description' => "for {$this->user->id} in {$this->tenantId}", 'mcp' => 'zz_tool'],
        ]]);
    });

    it('is found by its package and by its folder', function (string $module, string $tool): void {
        $folder = storage_path('framework/testing/zz-modules');
        foreach (['ZzCoreToolOwner' => 'app-modules/noerd', 'ZzSalesToolOwner' => 'vendor/acme/sales-php'] as $class => $path) {
            File::ensureDirectoryExists("{$folder}/{$path}");
            File::put("{$folder}/{$path}/{$class}.php", "<?php\n\nif (! class_exists('{$class}', false)) {\n    class {$class} {}\n}\n");
            require_once "{$folder}/{$path}/{$class}.php";
        }
        zzServeMcp()->extend('mcp', fn(): array => [zzTool('zz_core', 'ZzCoreToolOwner'), zzTool('zz_sales', 'ZzSalesToolOwner'), zzTool('zz_foreign', Str::class)]);

        $tools = array_filter(zzChannelGroups(['--module' => $module]), fn(string $group): bool => str_starts_with($group, 'tools:'), ARRAY_FILTER_USE_KEY);

        expect(array_keys(array_merge(...array_values($tools))))->toBe([$tool]);
    })->with([
        'the core by its package' => ['noerd/framework', 'zz_core'],
        'the core by its folder' => ['noerd', 'zz_core'],
        'a module by its package' => ['acme/sales-php', 'zz_sales'],
        'a module by its folder' => ['sales', 'zz_sales'],
        'the framework of another vendor' => ['laravel/framework', 'zz_foreign'],
    ]);
});

describe('for one person', function (): void {
    beforeEach(function (): void {
        $this->routeItems();
    });

    it('reads an all-digit username before an id', function (): void {
        config(['noerd.features.username_login' => true]);
        NoerdTenant::factory()->create()->addMember(NoerdUser::factory()->create(['username' => (string) $this->user->id]), 'USER');

        expect(zzChannelRows(['--user' => (string) $this->user->id]))->toBe([]);
    });

    it('leaves out what the person may not do', function (): void {
        allowOnlyReading();

        $rows = zzChannelRows(['--user' => (string) $this->user->id]);

        expect(zzOffered($rows, 'screen'))->toBe(['list', 'get'])
            ->and(zzOffered($rows, 'api'))->toBe(['list', 'get']);
    });

    it('leaves out an action whose named action the person lacks', function (): void {
        Gate::define(AccessHelper::ACTION_GATE, fn(mixed ...$arguments): bool => false);

        expect(array_keys(zzChannelRows(['--user' => $this->user->email])))->toBe(['list', 'get', 'create', 'update']);
    });

    it('shows nothing in a tenant without the app of the screens', function (): void {
        $other = NoerdTenant::factory()->create();
        $other->addMember($this->user, 'USER');

        expect(zzChannelRows(['--user' => (string) $this->user->id, '--tenant' => $other->name]))->toBe([]);
    });

    it('refuses a tenant the person does not work in', function (): void {
        $other = NoerdTenant::factory()->create();

        $this->artisan('noerd:channels', ['--user' => (string) $this->user->id, '--tenant' => (string) $other->id])
            ->expectsOutputToContain("does not work in the tenant [{$other->id}]")
            ->assertFailed()
            ->run();
    });
});

it('refuses what does not exist', function (array $options, string $error): void {
    $this->artisan('noerd:channels', $options)->expectsOutputToContain($error)->assertFailed()->run();
})->with([
    'a channel no module serves' => [['--channel' => ['mcp']], 'No channel [mcp]'],
    'a person' => [['--user' => 'nobody@example.test'], 'No user [nobody@example.test]'],
    'a tenant' => [['--tenant' => '999999'], 'No tenant with id 999999'],
    'an unknown tenant name' => [['--tenant' => 'acme'], 'No tenant named "acme"'],
]);

it('narrows to the channel and the app asked for', function (): void {
    expect(array_keys(zzChannelRows(['--channel' => ['api'], '--app' => 'zzscreen'])['list']))->toBe(['name', 'kind', 'description', 'api'])
        ->and(zzChannelRows(['--app' => 'ZZOTHER']))->toBe([]);
});

it('draws a matrix per resource, and the calls with -v', function (): void {
    $this->routeItems();

    $this->artisan('noerd:channels', ['--resource' => 'zz_screen_item'])
        ->expectsOutputToContain('✓')
        ->expectsOutputToContain('1 resource · Screen 5 · API 4')
        ->assertSuccessful()
        ->run();

    $this->artisan('noerd:channels', ['--resource' => 'zz_screen_item', '-v' => true])
        ->expectsOutputToContain('zz.items.index')
        ->expectsOutputToContain('GET api/resources/zz_screen_items')
        ->assertSuccessful()
        ->run();
});

it('lists the settings with the page of their route line', function (): void {
    $calls = array_filter(app(ChannelCatalogService::class)->calls(channels: [ResourceContext::SCREEN]), fn(ChannelCall $call): bool => $call->settings === 'system');

    expect(array_map(fn(ChannelCall $call): array => [$call->call, $call->name], array_values($calls)))
        ->toBe([['noerd.system-settings', 'get'], ['noerd.system-settings', 'update']]);
});

it('names the own account as the reason of the sign-in routes', function (): void {
    expect(app(ChannelCatalogService::class)->outsideChannels()[OutsideChannels::Account->label()])
        ->toContain('noerd.login.store', 'noerd.password.email', 'noerd.password.update');
});

it('lists the routes that write outside the resources by their reason', function (): void {
    Route::middleware('noerd')->group(function (): void {
        Route::post('zz-outside', fn() => null)->name('zz.outside')->outsideChannels(OutsideChannels::Webhook);
        Route::get('zz-outside', fn() => null)->name('zz.outside.show')->outsideChannels(OutsideChannels::Webhook);
    });
    Route::getRoutes()->refreshNameLookups();

    expect(Artisan::call('noerd:channels', ['--outside' => true, '--json' => true]))->toBe(0)
        ->and(json_decode(Artisan::output(), true)['Webhook'])->toBe(['zz.outside'])
        ->and(Artisan::call('noerd:channels', ['--outside' => true]))->toBe(0)
        ->and(Artisan::output())->toMatch('/Webhook\s*│ zz\.outside\s/');
});
