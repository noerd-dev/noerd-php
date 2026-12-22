<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Tests\Support\ResourceNamespace;
use Noerd\Tests\Support\UsesThrowawayProject;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, UsesThrowawayProject::class);

/**
 * Scaffold a module and answer its folder.
 */
function zzMakeModule(string $name = 'zz-widget'): string
{
    expect(Artisan::call('noerd:make-module', ['name' => $name, '--vendor' => 'acme', '--title' => "Zz Widget's Shop", '--icon' => 'box', '--no-interaction' => true]))->toBe(0, Artisan::output());

    return base_path("app-modules/{$name}");
}

beforeEach(function (): void {
    $this->startThrowawayProject();
});

afterEach(function (): void {
    ResourceNamespace::forget('Acme\\ZzWidget\\');
});

it('writes a package without a placeholder left and with PHP that parses', function (): void {
    $module = zzMakeModule();

    foreach (File::allFiles($module, true) as $file) {
        preg_match_all('/\{\{[A-Za-z_-]+\}\}/', $file->getContents(), $placeholders);
        // The install command fills the placeholders of the migration.
        $open = $file->getFilename() === 'add_zz-widget_tenant_app.php.stub' ? ['{{APP_NAME}}', '{{APP_TITLE}}', '{{APP_ICON}}', '{{APP_ROUTE}}'] : [];

        expect(array_values(array_unique($placeholders[0])))->toBe($open, $file->getRelativePathname());

        if ($file->getExtension() === 'php' && ! str_ends_with($file->getFilename(), '.blade.php')) {
            expect(fn(): array => PhpToken::tokenize($file->getContents(), TOKEN_PARSE))->not->toThrow(ParseError::class);
        }
    }

    expect("{$module}/app-configs/stubs/add_zz-widget_tenant_app.php.stub")->toBeFile();
});

it('requires the core of the scaffolding version and autoloads its tests for the host', function (): void {
    $composer = File::json(zzMakeModule() . '/composer.json');

    expect($composer['name'])->toBe('acme/zz-widget')
        ->and($composer['require']['noerd/framework'])->toMatch('/^\^\d+\.\d+$/')
        ->and($composer['autoload']['psr-4'])->toHaveKey('Acme\\ZzWidget\\Tests\\');
});

it('passes the boundary and the translation test it ships', function (): void {
    $module = zzMakeModule();

    expect(File::get("{$module}/tests/Feature/ModuleBoundaryTest.php"))->toContain('assertModuleBoundary(dirname(__DIR__, 2));')
        ->and(File::get("{$module}/tests/Feature/TranslationsTest.php"))->toContain('assertTranslationsComplete(');

    assertModuleBoundary($module);
    assertTranslationsComplete($module);
});

it('writes an install and an update command that know the app', function (): void {
    $commands = zzMakeModule() . '/src/Commands';

    expect(File::get("{$commands}/ZzWidgetInstallCommand.php"))
        ->toContain("protected \$signature = 'noerd:install-zz-widget';")
        ->toContain("return 'zz-widget';")
        ->toContain("return 'Zz Widget\\'s Shop';")
        ->toContain("return 'lucide:box';")
        ->and(File::get("{$commands}/ZzWidgetUpdateCommand.php"))
        ->toContain("protected \$signature = 'noerd:update-zz-widget';")
        ->toContain('class ZzWidgetUpdateCommand extends ZzWidgetInstallCommand');
});

it('registers the pages and field elements of the module with the frontend', function (): void {
    expect(File::get(zzMakeModule() . '/resources/js/noerd-module.ts'))
        ->toContain('export default function registerZzWidget(api: NoerdModuleApi): void')
        ->toContain("api.pages.registerGlob(import.meta.glob('./pages/**/*.tsx'), { prefix: 'zz-widget' })")
        ->toContain("api.fields.registerGlob(import.meta.glob('./fields/**/*.tsx'), { prefix: 'zz-widget' })");
});

it('writes a guideline for agents that Blade renders', function (): void {
    expect(Blade::render(File::get(zzMakeModule() . '/resources/boost/guidelines/core.blade.php')))
        ->toContain('acme/zz-widget')
        ->toContain('noerd:install-zz-widget');
});

it('answers the route of the app with its dashboard', function (): void {
    $module = zzMakeModule();
    // The install command publishes the YAML into the project.
    File::copyDirectory("{$module}/app-configs/zz-widget", appConfigsPath('zz-widget'));
    StaticConfigHelper::flushRuntimeCaches();
    ResourceNamespace::load('Acme\\ZzWidget\\', "{$module}/src");
    $this->app->register('Acme\\ZzWidget\\Providers\\ZzWidgetServiceProvider');
    Route::getRoutes()->refreshNameLookups();
    actingAsNoerdUserForApp('ZZ-WIDGET');

    $this->get('/zz-widget')
        ->assertOk()
        ->assertInertia(fn(AssertableInertia $page) => $page
            ->component('zz-widget/ZzWidgetDashboard', false)
            ->where('dashboard.title', "Zz Widget's Shop")
            ->where('dashboard.sections.0.text', 'Add your first cards here.'));

    expect("{$module}/resources/js/pages/ZzWidgetDashboard.tsx")->toBeFile()
        ->and(Artisan::call('noerd:lint'))->toBe(0, Artisan::output())
        ->and(Artisan::output())->not->toContain('zz-widget');
});

it('prepares the project once and keeps what is there', function (array $repositories, array $expected): void {
    File::ensureDirectoryExists("{$this->projectPath}/tests");
    File::put("{$this->projectPath}/tests/Pest.php", "<?php\n\npest()->extend(Tests\\TestCase::class)->in('Feature');\n");
    File::put("{$this->projectPath}/phpunit.xml", "<phpunit>\n    <testsuites>\n        <testsuite name=\"Feature\"><directory>tests/Feature</directory></testsuite>\n    </testsuites>\n</phpunit>\n");
    File::put("{$this->projectPath}/composer.json", json_encode([
        'name' => 'zz/host',
        'require' => ['zz/aaa' => '*', 'php' => '^8.5', 'acme/zz-gadget' => '^2.0'],
        'repositories' => $repositories,
        'config' => ['allow-plugins' => new stdClass()],
    ]));

    zzMakeModule();
    zzMakeModule('zz-gadget');

    $composer = File::get("{$this->projectPath}/composer.json");

    expect(json_decode($composer, true)['require'])->toBe(['php' => '^8.5', 'acme/zz-gadget' => '^2.0', 'acme/zz-widget' => '*@dev', 'zz/aaa' => '*'])
        ->and(json_decode($composer, true)['repositories'])->toBe($expected)
        ->and($composer)->toContain('"allow-plugins": {}')
        ->and(mb_substr_count(File::get("{$this->projectPath}/phpunit.xml"), './app-modules/*/tests'))->toBe(1)
        ->and(mb_substr_count(File::get("{$this->projectPath}/tests/Pest.php"), '\\Noerd\\Testing\\HelperLoader::load();'))->toBe(1);
})->with(function (): array {
    $single = ['type' => 'path', 'url' => 'app-modules/noerd'];
    $modules = ['type' => 'path', 'url' => 'app-modules/*', 'options' => ['symlink' => true]];

    return [
        'no repository' => [[], [$modules]],
        'a list of repositories' => [[$single], [$single, $modules]],
        'named repositories' => [['noerd' => $single], ['noerd' => $single, 'app-modules' => $modules]],
    ];
});

it('asks for name, vendor, title and icon', function (): void {
    $this->artisan('noerd:make-module')
        ->expectsQuestion('Module name (e.g. inventory, business-hours)', 'BusinessHours')
        ->expectsQuestion('Vendor (starts the package name and the namespace)', 'Acme Tools')
        ->expectsQuestion('App Title (display name, e.g. Inventory Management)', 'Zz Hours')
        ->expectsQuestion('Search for a Lucide icon', 'clock')
        ->expectsQuestion('Search for a Lucide icon', 'lucide:clock')
        ->expectsOutputToContain('composer update acme-tools/business-hours')
        ->assertSuccessful()
        ->run();

    expect(File::get("{$this->projectPath}/app-modules/business-hours/src/Commands/BusinessHoursInstallCommand.php"))
        ->toContain('namespace AcmeTools\\BusinessHours\\Commands;')
        ->toContain("return 'lucide:clock';")
        ->toContain("return 'Zz Hours';");
});

it('takes the vendor of the project unless one is given', function (?string $project, ?string $option, string $package, string $namespace): void {
    File::put("{$this->projectPath}/composer.json", json_encode($project === null ? new stdClass() : ['name' => $project]));

    $this->artisan('noerd:make-module', ['name' => 'zz-widget', '--vendor' => $option, '--title' => 'Zz', '--icon' => 'box', '--no-interaction' => true])->assertSuccessful()->run();

    $composer = File::json("{$this->projectPath}/app-modules/zz-widget/composer.json");

    expect($composer['name'])->toBe($package)
        ->and(array_key_first($composer['autoload']['psr-4']))->toBe($namespace)
        ->and(File::json("{$this->projectPath}/composer.json")['require'])->toBe([$package => '*@dev']);
})->with([
    'the project' => ['acme/shop', null, 'acme/zz-widget', 'Acme\\ZzWidget\\'],
    'the option' => ['acme/shop', 'Big Tools', 'big-tools/zz-widget', 'BigTools\\ZzWidget\\'],
    'the folder of a project named by Laravel' => ['laravel/laravel', null, 'zz-project/zz-widget', 'ZzProject\\ZzWidget\\'],
    'the folder of a project without a name' => [null, null, 'zz-project/zz-widget', 'ZzProject\\ZzWidget\\'],
]);

it('writes nothing for a vendor no namespace starts with', function (): void {
    $this->artisan('noerd:make-module', ['name' => 'zz-widget', '--vendor' => '3d', '--title' => 'Zz', '--icon' => 'box', '--no-interaction' => true])
        ->expectsOutputToContain('Invalid vendor')
        ->assertFailed()
        ->run();

    expect(File::directories("{$this->projectPath}/app-modules"))->toBe([]);
});

it('writes nothing for a name that is no key', function (string $name): void {
    $this->artisan('noerd:make-module', ['name' => $name, '--title' => 'Zz', '--icon' => 'box', '--no-interaction' => true])
        ->expectsOutputToContain('Invalid module name')
        ->assertFailed()
        ->run();

    expect(File::directories("{$this->projectPath}/app-modules"))->toBe([]);
})->with(['a leading digit' => ['2shop'], 'a slash' => ['zz/evil'], 'a dot' => ['zz.dot']]);

it('writes nothing without an icon, over an existing folder or into a project without noerd', function (): void {
    $options = ['name' => 'zz-stock', '--title' => 'Zz Stock', '--icon' => 'box', '--no-interaction' => true];

    $this->artisan('noerd:make-module', [...$options, '--icon' => null])->expectsOutputToContain('--icon option is required')->assertFailed()->run();

    File::ensureDirectoryExists("{$this->projectPath}/app-modules/zz-stock");
    $this->artisan('noerd:make-module', $options)->expectsOutputToContain('Module directory already exists')->assertFailed()->run();
    expect(File::allFiles("{$this->projectPath}/app-modules/zz-stock"))->toBe([]);

    File::deleteDirectory("{$this->projectPath}/app-modules/zz-stock");
    File::delete("{$this->projectPath}/config/noerd.php");
    $this->artisan('noerd:make-module', $options)->expectsOutputToContain('has not been installed yet')->assertFailed()->run();
    expect(File::directories("{$this->projectPath}/app-modules"))->toBe([]);
});
