<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia;
use Noerd\Helpers\RoutePrefix;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Helpers\StubPaths;
use Noerd\Models\NoerdLanguage;
use Noerd\Models\NoerdSettings;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Resources\Action;
use Noerd\Resources\Core\NoerdLanguageResource;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Resources\Dialog;
use Noerd\Resources\Lookup;
use Noerd\Services\CustomPageDirectoryService;
use Noerd\Tests\Support\ResourceNamespace;
use Noerd\Tests\Support\UsesThrowawayProject;
use Noerd\Tests\Support\ZzGeneratedThing;
use Noerd\Tests\TestCase;
use Symfony\Component\Finder\SplFileInfo;
use Symfony\Component\Yaml\Yaml;

uses(TestCase::class, RefreshDatabase::class, UsesThrowawayProject::class);

/**
 * Run a generator and answer the files it created, none with a placeholder left.
 *
 * @param  array<string, mixed>  $arguments
 * @return list<string>
 */
function zzGenerate(string $command, array $arguments = [], string $app = 'zzgen'): array
{
    $files = fn(): array => array_map(fn(SplFileInfo $file): string => $file->getRelativePathname(), File::allFiles(base_path()));
    $before = $files();

    expect(Artisan::call($command, [...$arguments, '--app' => $app, '--no-interaction' => true]))->toBe(0, Artisan::output());

    $created = array_values(array_diff($files(), $before));

    foreach ($created as $file) {
        expect(File::get(base_path($file)))->not->toMatch('/\{\{[A-Za-z]+\}\}/', $file);
    }

    return $created;
}

/**
 * Load the generated classes and routes and sign in a user of the app.
 */
function zzOpenGenerated(): NoerdUser
{
    ResourceNamespace::load('App\\', app_path());
    app(ResourceDirectory::class)->addNamespace('App\\Resources');
    app(ResourceDirectory::class)->forget();
    app(CustomPageDirectoryService::class)->forget();
    StaticConfigHelper::flushRuntimeCaches();
    require base_path('routes/web.php');
    Route::getRoutes()->refreshNameLookups();

    return actingAsNoerdUserForApp('ZZGEN');
}

/**
 * @return list<string|null>
 */
function zzNavigationRoutes(string $file): array
{
    return array_merge(...array_map(fn(array $block): array => array_column($block['entries'], 'route'), Yaml::parseFile($file)['blocks']));
}

beforeEach(function (): void {
    $this->startThrowawayProject();
    $this->addProjectApp('zzgen');

    Schema::create('zz_generated_things', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('tenant_id')->nullable();
        $table->string('name');
        $table->text('note')->nullable();
        $table->boolean('is_active')->default(true);
        $table->json('settings')->nullable();
        $table->text('internal_note')->nullable();
        $table->string('api_token')->nullable();
        $table->timestamps();
    });
});

dataset('screen generators', [
    'resource' => ['noerd:make-resource', ['model' => ZzGeneratedThing::class], 'zzgen.zz-generated-things.index'],
    'custom page' => ['noerd:make-custom-page', ['name' => 'stock-report'], 'zzgen.stock-report'],
    'dashboard' => ['noerd:make-dashboard', [], 'zzgen'],
    'dialog' => ['noerd:make-dialog', ['name' => 'WelcomeGuest'], 'zzgen.welcome-guest'],
    'settings' => ['noerd:make-settings', ['model' => NoerdSettings::class], 'zzgen.settings'],
]);

it('links the screen in an empty navigation and changes nothing the second time', function (string $command, array $arguments, string $route): void {
    $navigation = appConfigsPath('zzgen/navigation.yml');
    File::put($navigation, "blocks: []\n");
    $contents = fn(): array => collect(File::allFiles(base_path()))->mapWithKeys(fn(SplFileInfo $file): array => [$file->getRelativePathname() => $file->getContents()])->all();

    foreach (zzGenerate($command, $arguments) as $file) {
        File::append(base_path($file), "\n");
    }
    $edited = $contents();

    expect(zzNavigationRoutes($navigation))->toBe([$route])
        ->and(zzGenerate($command, $arguments))->toBe([])
        ->and($contents())->toBe($edited);
})->with('screen generators');

it('asks nothing while the project has no navigation file', function (string $command, array $arguments): void {
    File::delete(appConfigsPath('zzgen/navigation.yml'));

    $this->artisan($command, [...$arguments, '--app' => 'zzgen'])->assertSuccessful()->run();
})->with([
    'resource' => ['noerd:make-resource', ['model' => ZzGeneratedThing::class]],
    'custom page' => ['noerd:make-custom-page', ['name' => 'stock-report']],
]);

it('leaves a file that is no navigation alone', function (string $command, array $arguments): void {
    File::put(appConfigsPath('zzgen/navigation.yml'), "Zz\n");

    expect(Artisan::call($command, [...$arguments, '--app' => 'zzgen', '--no-interaction' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('Not readable as a navigation')
        ->and(File::get(appConfigsPath('zzgen/navigation.yml')))->toBe("Zz\n");
})->with([
    'dashboard' => ['noerd:make-dashboard', []],
    'custom page' => ['noerd:make-custom-page', ['name' => 'stock-report']],
]);

it('links nothing the person declines', function (): void {
    File::put(appConfigsPath('zzgen/navigation.yml'), "blocks: []\n");

    $this->artisan('noerd:make-dashboard', ['--app' => 'zzgen'])
        ->expectsConfirmation('Add the navigation entry Dashboard (zzgen) to zzgen/navigation.yml?', 'no')
        ->assertSuccessful()
        ->run();

    expect(File::get(appConfigsPath('zzgen/navigation.yml')))->toBe("blocks: []\n");
});

it('writes the entry into the text of the navigation and keeps its comments', function (string $command, array $arguments, string $after): void {
    File::put(appConfigsPath('zzgen/navigation.yml'), <<<'YAML'
        # The menu of the app
        blocks:
          - title: Daily # first
            entries:
              - title: Orders
                route: zzgen.orders
                #icon: box

          - title: Collections
            source: collections
        YAML . "\n");

    zzGenerate($command, $arguments);

    expect(File::get(appConfigsPath('zzgen/navigation.yml')))->toBe($after);
})->with([
    'a page behind the last entry' => ['noerd:make-custom-page', ['name' => 'stock-report'], <<<'YAML'
        # The menu of the app
        blocks:
          - title: Daily # first
            entries:
              - title: Orders
                route: zzgen.orders
                #icon: box
              - title: Stock Report
                route: zzgen.stock-report
                icon: layers

          - title: Collections
            source: collections

        YAML],
    'the dashboard on top' => ['noerd:make-dashboard', [], <<<'YAML'
        # The menu of the app
        blocks:
          - title: Daily # first
            entries:
              - title: Dashboard
                route: zzgen
                icon: house
              - title: Orders
                route: zzgen.orders
                #icon: box

          - title: Collections
            source: collections

        YAML],
]);

it('leaves an entry commented out by the project out', function (): void {
    $navigation = "blocks:\n  - title: Overview\n    entries:\n      #- title: Stock Report\n      #  route: zzgen.stock-report\n      - title: Orders\n        route: zzgen.orders\n";
    File::put(appConfigsPath('zzgen/navigation.yml'), $navigation);

    zzGenerate('noerd:make-custom-page', ['name' => 'stock-report']);

    expect(File::get(appConfigsPath('zzgen/navigation.yml')))->toBe($navigation);
});

it('adds its line to the group of the noerd middleware', function (string $group): void {
    File::put(base_path('routes/web.php'), "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\n{$group}\n    Route::get('zz-first', fn () => 'zz');\n});\n\nRoute::get('/', fn () => 'zz');\n");

    zzGenerate('noerd:make-custom-page', ['name' => 'stock-report']);
    zzGenerate('noerd:make-custom-page', ['name' => 'price-report']);

    expect(File::get(base_path('routes/web.php')))
        ->toContain("{$group}\n    Route::get('zz-first', fn () => 'zz');\n    Route::noerd('zzgen/stock-report', StockReport::class);\n    Route::noerd('zzgen/price-report', PriceReport::class);\n});\n\nRoute::get('/', fn () => 'zz');\n");
})->with([
    'as the generators write it' => ["Route::middleware(['noerd'])->group(function (): void {"],
    'as an array' => ["Route::group(['middleware' => ['noerd']], function () {"],
]);

it('puts a screen of the setup below its prefix', function (): void {
    zzGenerate('noerd:make-custom-page', ['name' => 'zz-setup-report'], 'setup');
    zzGenerate('noerd:make-custom-page', ['name' => 'zz-setup-report'], 'setup');
    zzOpenGenerated();

    expect(route('setup.zz-setup-report', absolute: false))->toBe('/' . RoutePrefix::path('setup') . '/zz-setup-report')
        ->and(mb_substr_count(File::get(base_path('routes/web.php')), 'ZzSetupReport::class'))->toBe(1)
        ->and(Yaml::parseFile(appConfigsPath('setup/custom/zz-setup-report.yml')))->toBe(['access' => 'admin', 'channels' => ['screen']]);
});

it('writes a class into a subfolder', function (string $name): void {
    expect(zzGenerate('noerd:make-custom-page', ['name' => $name]))->toEqualCanonicalizing([
        'app/CustomPages/Reports/StockReport.php',
        'app-configs/zzgen/custom/stock-report.yml',
        'resources/js/noerd/pages/zzgen/StockReport.tsx',
    ]);

    zzOpenGenerated();

    $this->get('/zzgen/stock-report')->assertOk();
})->with(['Reports/StockReport', 'Reports\\StockReport', 'reports/stock-report']);

it('refuses a name no class can have', function (string $command, array $arguments): void {
    $this->artisan($command, [...$arguments, '--app' => 'zzgen', '--no-interaction' => true])->expectsOutputToContain('cannot be generated')->assertFailed()->run();

    expect(app_path())->not->toBeDirectory()
        ->and(File::get(base_path('routes/web.php')))->toBe("<?php\n");
})->with([
    'a reserved word' => ['noerd:make-custom-page', ['name' => 'list']],
    'a type' => ['noerd:make-action', ['name' => 'String', '--resource' => 'noerd_language']],
    'a digit first' => ['noerd:make-dialog', ['name' => '2-steps']],
    'a path' => ['noerd:make-lookup', ['name' => '../Evil', '--resource' => 'noerd_language']],
    'its own base class' => ['noerd:make-action', ['name' => 'action', '--resource' => 'noerd_language']],
    'its model' => ['noerd:make-lookup', ['name' => 'NoerdLanguage', '--resource' => 'noerd_language']],
]);

it('fails rather than write a route file that does not parse', function (string $command, array $arguments): void {
    File::put(base_path('routes/web.php'), "<?php\n\nRoute::get('/', function () {\n");

    $this->artisan($command, [...$arguments, '--app' => 'zzgen', '--no-interaction' => true])
        ->expectsOutputToContain('would not parse')
        ->assertFailed()
        ->run();

    expect(File::get(base_path('routes/web.php')))->toBe("<?php\n\nRoute::get('/', function () {\n");
})->with([
    'resource' => ['noerd:make-resource', ['model' => ZzGeneratedThing::class]],
    'custom page' => ['noerd:make-custom-page', ['name' => 'stock-report']],
    'dashboard' => ['noerd:make-dashboard', []],
]);

it('takes a stub of the project before the one of the core', function (): void {
    foreach (['action', 'resource'] as $stub) {
        File::ensureDirectoryExists(base_path('stubs/noerd/resource'));
        File::put(base_path("stubs/noerd/resource/{$stub}.stub"), File::get(StubPaths::resolve("resource/{$stub}.stub")) . "\n// {{Class}} of the project\n");
    }

    zzGenerate('noerd:make-action', ['name' => 'ZzFirst', '--resource' => 'noerd_language']);
    zzGenerate('noerd:make-resource', ['model' => ZzGeneratedThing::class]);

    expect(File::get(app_path('Actions/ZzFirst.php')))->toContain('// ZzFirst of the project')
        ->and(File::get(app_path('Resources/ZzGeneratedThingResource.php')))->toContain('// ZzGeneratedThingResource of the project');

    File::deleteDirectory(base_path('stubs'));
    zzGenerate('noerd:make-action', ['name' => 'ZzSecond', '--resource' => 'noerd_language']);

    expect(File::get(app_path('Actions/ZzSecond.php')))->toContain('extends Action')
        ->and(fn(): string => StubPaths::resolve('resource/zz-nothing.stub'))->toThrow(RuntimeException::class, 'Stub not found: resource/zz-nothing.stub.');
});

describe('noerd:make-resource', function (): void {
    it('writes a list and a form that answer their routes', function (): void {
        expect(zzGenerate('noerd:make-resource', ['model' => ZzGeneratedThing::class]))->toEqualCanonicalizing([
            'app/Resources/ZzGeneratedThingResource.php',
            'app-configs/zzgen/lists/zz-generated-things-list.yml',
            'app-configs/zzgen/details/zz-generated-thing-detail.yml',
            'resources/js/noerd/pages/zzgen/ZzGeneratedThingsList.tsx',
            'resources/js/noerd/pages/zzgen/ZzGeneratedThingDetail.tsx',
        ]);
        expect(Yaml::parseFile(appConfigsPath('zzgen/navigation.yml'))['blocks'][0]['entries'][1])
            ->toMatchArray(['route' => 'zzgen.zz-generated-things.index', 'newRoute' => 'zzgen.zz-generated-things.create']);

        $user = zzOpenGenerated();
        $thing = ZzGeneratedThing::query()->create(['tenant_id' => $user->selected_tenant_id, 'name' => 'Zz first thing']);

        $this->get('/zzgen/zz-generated-things')
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->component('zzgen/ZzGeneratedThingsList', false)
                ->where('list.rows.0.cells', fn($cells): bool => str_contains((string) json_encode($cells), 'Zz first thing'))
                ->where('list.header.primary.0.link.url', '/zzgen/zz-generated-things/create')
                ->where('list.rows.0.link.url', "/zzgen/zz-generated-things/{$thing->id}/edit"));

        foreach (["/zzgen/zz-generated-things/{$thing->id}/edit" => false, "/zzgen/zz-generated-things/{$thing->id}" => true] as $url => $readOnly) {
            Inertia::flushShared();
            $this->get($url)
                ->assertOk()
                ->assertInertia(fn(AssertableInertia $page) => $page->component('zzgen/ZzGeneratedThingDetail', false)->where('detail.page.readOnly', $readOnly));
        }

        $this->post('/zzgen/zz-generated-things', ['record' => ['name' => 'Zz second thing']])
            ->assertRedirect(route('zzgen.zz-generated-things.edit', ['modelId' => $thing->id + 1]));
        $this->delete("/zzgen/zz-generated-things/{$thing->id}")->assertRedirect(route('zzgen.zz-generated-things.index'));

        expect(ZzGeneratedThing::query()->pluck('name')->all())->toBe(['Zz second thing']);
    });

    it('opens the screen and MCP and offers further options that hold once their # is removed', function (string $file): void {
        zzGenerate('noerd:make-resource', ['model' => ZzGeneratedThing::class]);
        $yaml = File::get(appConfigsPath("zzgen/{$file}"));

        expect(Yaml::parse($yaml))->toMatchArray(['apps' => ['ZZGEN'], 'channels' => ['screen', 'mcp']])
            ->and(Yaml::parse((string) preg_replace('/^(\s*)#/m', '$1', $yaml)))->toMatchArray(['channels' => ['screen', 'api', 'mcp', 'agent']]);
    })->with(['list' => ['lists/zz-generated-things-list.yml'], 'form' => ['details/zz-generated-thing-detail.yml']]);

    it('leaves hidden and secret columns out and names the secret ones', function (): void {
        expect(Artisan::call('noerd:make-resource', ['model' => ZzGeneratedThing::class, '--app' => 'zzgen', '--no-interaction' => true]))->toBe(0)
            ->and(Artisan::output())->toContain('they hold secrets: api_token')
            ->and(array_column(Yaml::parseFile(appConfigsPath('zzgen/lists/zz-generated-things-list.yml'))['columns'], 'field'))
            ->toBe(['name', 'note', 'is_active'])
            ->and(array_column(Yaml::parseFile(appConfigsPath('zzgen/details/zz-generated-thing-detail.yml'))['fields'], 'type', 'field'))
            ->toBe(['name' => 'text', 'note' => 'textarea', 'is_active' => 'checkbox']);
    });

    it('writes nothing while its key names the resource of another model', function (): void {
        app(ResourceDirectory::class)->addNamespace(ResourceNamespace::of(['ZzGeneratedThingResource' => ['model' => NoerdTenant::class, 'list' => 'zzother::zz-tenants-list']]));

        $this->artisan('noerd:make-resource', ['model' => ZzGeneratedThing::class, '--app' => 'zzgen', '--no-interaction' => true])
            ->expectsOutputToContain('[zz_generated_thing] names the resource of')
            ->assertFailed()
            ->run();

        expect(app_path())->not->toBeDirectory()
            ->and(File::get(base_path('routes/web.php')))->toBe("<?php\n");
    });

    it('writes into a module and publishes its YAML into the project', function (): void {
        $this->addProjectModule('zzgenmod', 'Noerd\\Zzgenmod\\');

        expect(zzGenerate('noerd:make-resource', ['model' => ZzGeneratedThing::class], 'zzgenmod'))->toEqualCanonicalizing([
            'app-modules/zzgenmod/src/Resources/ZzGeneratedThingResource.php',
            'app-modules/zzgenmod/app-configs/zzgenmod/lists/zz-generated-things-list.yml',
            'app-modules/zzgenmod/app-configs/zzgenmod/details/zz-generated-thing-detail.yml',
            'app-modules/zzgenmod/resources/js/noerd-module.ts',
            'app-modules/zzgenmod/resources/js/pages/ZzGeneratedThingsList.tsx',
            'app-modules/zzgenmod/resources/js/pages/ZzGeneratedThingDetail.tsx',
            'app-configs/zzgenmod/lists/zz-generated-things-list.yml',
            'app-configs/zzgenmod/details/zz-generated-thing-detail.yml',
        ])
            ->and(File::get(base_path('app-modules/zzgenmod/routes/zzgenmod-routes.php')))
            ->toContain('use Noerd\\Zzgenmod\\Resources\\ZzGeneratedThingResource;')
            ->toContain("Route::noerd('zzgenmod/zz-generated-things', ZzGeneratedThingResource::class);")
            ->and(File::get(base_path('routes/web.php')))->toBe("<?php\n")
            ->and(File::get(base_path('app-modules/zzgenmod/resources/js/noerd-module.ts')))
            ->toContain("api.pages.registerGlob(import.meta.glob('./pages/**/*.tsx'), { prefix: 'zzgenmod' })");

        foreach (['app-modules/zzgenmod/app-configs', 'app-configs'] as $folder) {
            expect(zzNavigationRoutes(base_path("{$folder}/zzgenmod/navigation.yml")))->toBe(['zzgenmod', 'zzgenmod.zz-generated-things.index']);
        }
    });
});

describe('noerd:make-custom-page', function (): void {
    it('writes a page that answers its route and names its tool', function (): void {
        expect(zzGenerate('noerd:make-custom-page', ['name' => 'stock-report']))->toEqualCanonicalizing([
            'app/CustomPages/StockReport.php',
            'app-configs/zzgen/custom/stock-report.yml',
            'resources/js/noerd/pages/zzgen/StockReport.tsx',
        ]);

        zzOpenGenerated();

        $this->get('/zzgen/stock-report')
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->component('zzgen/StockReport', false)
                ->where('title', 'Stock Report')
                ->where('custom.tools.currentTime.readOnly', true));
    });

    it('adds its route next to a class whose name ends the same', function (): void {
        File::append(base_path('routes/web.php'), "\n// StockReport::class\n");

        zzGenerate('noerd:make-custom-page', ['name' => 'report']);

        expect(File::get(base_path('routes/web.php')))->toContain("Route::noerd('zzgen/report', Report::class);");
    });

    it('tells a module that registers no pages the line it lacks', function (): void {
        $registration = $this->addProjectModule('zzgenmod', 'Noerd\\Zzgenmod\\') . '/resources/js/noerd-module.ts';
        File::ensureDirectoryExists(dirname($registration));
        File::put($registration, "export default function register(): void {}\n");

        expect(Artisan::call('noerd:make-custom-page', ['name' => 'stock-report', '--app' => 'zzgenmod', '--no-interaction' => true]))->toBe(0)
            ->and(Artisan::output())->toContain("api.pages.registerGlob(import.meta.glob('./pages/**/*.tsx'), { prefix: 'zzgenmod' })")
            ->and(File::get($registration))->toBe("export default function register(): void {}\n")
            ->and(base_path('app-modules/zzgenmod/resources/js/pages/StockReport.tsx'))->toBeFile()
            ->and(File::get(base_path('app-modules/zzgenmod/src/CustomPages/StockReport.php')))->toContain('namespace Noerd\\Zzgenmod\\CustomPages;');
    });
});

describe('noerd:make-dashboard', function (): void {
    it('writes a dashboard that answers the route of the app', function (): void {
        expect(zzGenerate('noerd:make-dashboard'))->toEqualCanonicalizing([
            'app/Dashboards/ZzgenDashboard.php',
            'app-configs/zzgen/dashboards/zzgen-dashboard.yml',
            'resources/js/noerd/pages/zzgen/ZzgenDashboard.tsx',
        ]);

        zzOpenGenerated();

        $this->get('/zzgen')
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->component('zzgen/ZzgenDashboard', false)
                ->where('dashboard.sections.0.text', 'Add your first cards here.'));
    });
});

describe('noerd:make-dialog', function (): void {
    it('writes a dialog that runs on a route of its own', function (): void {
        expect(zzGenerate('noerd:make-dialog', ['name' => 'WelcomeGuest']))->toEqualCanonicalizing([
            'app/Dialogs/WelcomeGuest.php',
            'app-configs/zzgen/dialogs/welcome-guest-dialog.yml',
        ]);

        zzOpenGenerated();

        $this->get('/zzgen/welcome-guest')->assertOk()->assertInertia(fn(AssertableInertia $page) => $page->component('noerd/Dialog', false));
        $this->post('/zzgen/welcome-guest', ['record' => ['name' => 'Ada']], TestCase::FRAME_WRITE)
            ->assertOk()
            ->assertJson(['flash' => ['message' => 'Done'], 'close' => true]);
    });
});

describe('a step of a resource', function (): void {
    it('takes the record unless told otherwise, and leaves the routes alone', function (string $command, array $options, string $file, string $parent, array $parameters): void {
        $name = basename($file, '.php');
        $created = zzGenerate($command, ['name' => $name, '--resource' => 'noerd_language', ...$options]);
        ResourceNamespace::load('App\\', app_path());
        $step = new ReflectionClass('App\\' . strtr(mb_substr($file, 0, -4), '/', '\\'));

        expect($created)->toContain("app/{$file}")
            ->and($step->isSubclassOf($parent))->toBeTrue()
            ->and($step->getProperty('resource')->getDefaultValue())->toBe(NoerdLanguageResource::class)
            ->and(array_map(fn(ReflectionParameter $parameter): string => (string) $parameter->getType(), $step->getMethod('handle')->getParameters()))->toBe($parameters)
            ->and(File::get(base_path('routes/web.php')))->toBe("<?php\n");
    })->with([
        'action on a record' => ['noerd:make-action', [], 'Actions/ZzArchiveLanguage.php', Action::class, [NoerdLanguage::class]],
        'action without a record' => ['noerd:make-action', ['--without-record' => true], 'Actions/ZzArchiveLanguages.php', Action::class, []],
        'lookup on a record' => ['noerd:make-lookup', [], 'Lookups/ZzLanguageUse.php', Lookup::class, [NoerdLanguage::class]],
        'lookup without a record' => ['noerd:make-lookup', ['--without-record' => true], 'Lookups/ZzLanguageCount.php', Lookup::class, []],
        'dialog on a record' => ['noerd:make-dialog', [], 'Dialogs/RenameLanguage.php', Dialog::class, [NoerdLanguage::class, 'string']],
        'dialog without a record' => ['noerd:make-dialog', ['--without-record' => true], 'Dialogs/ImportLanguages.php', Dialog::class, ['string']],
    ]);

    it('needs a resource that exists', function (string $command): void {
        $this->artisan($command, ['name' => 'ZzNothing', '--resource' => 'zz_nothing', '--app' => 'zzgen', '--no-interaction' => true])
            ->expectsOutputToContain('No resource [zz_nothing] exists')
            ->assertFailed()
            ->run();
    })->with(['noerd:make-action', 'noerd:make-lookup', 'noerd:make-dialog']);
});

describe('noerd:make-settings', function (): void {
    it('writes a form of the settings that answers its route', function (): void {
        File::ensureDirectoryExists(app_path('Models'));
        File::put(app_path('Models/ZzStockSettings.php'), "<?php\n\nnamespace App\\Models;\n\nclass ZzStockSettings extends \\Noerd\\Models\\NoerdSettings\n{\n    protected \$table = 'noerd_settings';\n}\n");
        ResourceNamespace::load('App\\', app_path());

        expect(zzGenerate('noerd:make-settings', ['model' => 'ZzStockSettings']))->toEqualCanonicalizing([
            'app-configs/zzgen/settings/zz-stock-settings.yml',
            'resources/js/noerd/pages/zzgen/ZzStockSettings.tsx',
        ])
            ->and(array_column(Yaml::parseFile(appConfigsPath('zzgen/settings/zz-stock-settings.yml'))['fields'], 'field'))->toContain('locale')->not->toContain('tenant_id');

        zzOpenGenerated();

        $this->get('/zzgen/settings')->assertOk()->assertInertia(fn(AssertableInertia $page) => $page->component('zzgen/ZzStockSettings', false));
    });

    it('describes the columns of the table like a form', function (): void {
        Schema::create('zz_limit_settings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('sender');
            $table->string('currency')->default('EUR');
            $table->integer('max_guests');
        });
        File::ensureDirectoryExists(app_path('Models'));
        File::put(app_path('Models/ZzLimitSettings.php'), "<?php\n\nnamespace App\\Models;\n\nclass ZzLimitSettings extends \\Noerd\\Models\\NoerdSettings\n{\n    protected \$table = 'zz_limit_settings';\n}\n");
        ResourceNamespace::load('App\\', app_path());

        zzGenerate('noerd:make-settings', ['model' => 'ZzLimitSettings']);

        expect(Yaml::parseFile(appConfigsPath('zzgen/settings/zz-limit-settings.yml'))['fields'])->toBe([
            ['field' => 'sender', 'label' => 'Sender', 'type' => 'text', 'span' => 6, 'required' => true],
            ['field' => 'currency', 'label' => 'Currency', 'type' => 'text', 'span' => 6],
            ['field' => 'max_guests', 'label' => 'Max Guests', 'type' => 'number', 'format' => 'integer', 'span' => 6, 'required' => true],
        ]);
    });

    it('refuses a model that is no tenant singleton', function (): void {
        $this->artisan('noerd:make-settings', ['model' => ZzGeneratedThing::class, '--app' => 'zzgen', '--no-interaction' => true])
            ->expectsOutputToContain('is no model implementing TenantSingletonContract')
            ->assertFailed()
            ->run();
    });
});
