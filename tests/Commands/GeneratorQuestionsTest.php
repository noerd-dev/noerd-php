<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Noerd\Commands\MakeDashboardCommand;
use Noerd\Models\NoerdApp;
use Noerd\Models\NoerdSettings;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Tests\Support\ResourceNamespace;
use Noerd\Tests\Support\UsesThrowawayProject;
use Noerd\Tests\Support\ZzGeneratedThing;
use Noerd\Tests\TestCase;
use Symfony\Component\Yaml\Yaml;

uses(TestCase::class, RefreshDatabase::class, UsesThrowawayProject::class);

beforeEach(function (): void {
    $this->startThrowawayProject();
});

it('overwrites a file once the person confirms', function (): void {
    $arguments = ['name' => 'ZzArchive', '--resource' => 'noerd_language', '--app' => 'zzgen'];
    $this->artisan('noerd:make-action', $arguments)->assertSuccessful()->run();
    $generated = File::get(app_path('Actions/ZzArchive.php'));
    File::append(app_path('Actions/ZzArchive.php'), '// Zz mine');

    $this->artisan('noerd:make-action', $arguments)
        ->expectsOutputToContain('File already exists: ' . app_path('Actions/ZzArchive.php'))
        ->expectsConfirmation('Overwrite it?', 'yes')
        ->assertSuccessful()
        ->run();

    expect(File::get(app_path('Actions/ZzArchive.php')))->toBe($generated);
});

describe('the model', function (): void {
    it('is found by its short name in the modules', function (): void {
        $module = $this->addProjectModule('zzgenmod', 'Noerd\\');
        File::ensureDirectoryExists("{$this->projectPath}/app-modules/zz-no-package");

        expect(Artisan::call('noerd:make-settings', ['model' => 'NoerdSettings', '--app' => 'zzgenmod', '--with-class' => true, '--no-interaction' => true]))->toBe(0, Artisan::output())
            ->and(File::get("{$module}/src/Settings/NoerdSettingsDefinition.php"))->toContain('use Noerd\\Models\\NoerdSettings;')->toContain('return NoerdSettings::class;');
    });

    it('is asked for while several have the name', function (): void {
        $this->addProjectModule('zzgenmod', 'Noerd\\');
        File::ensureDirectoryExists(app_path('Models'));
        File::put(app_path('Models/NoerdSettings.php'), "<?php\n\nnamespace App\\Models;\n\nclass NoerdSettings extends \\Noerd\\Models\\NoerdSettings {}\n");
        ResourceNamespace::load('App\\', app_path());

        $this->artisan('noerd:make-settings', ['model' => 'NoerdSettings', '--app' => 'zzgen', '--with-class' => true])
            ->expectsQuestion('Multiple models found for "NoerdSettings". Which one should be used?', NoerdSettings::class)
            ->assertSuccessful()
            ->run();

        expect(File::get(app_path('Settings/NoerdSettingsDefinition.php')))->toContain('use Noerd\\Models\\NoerdSettings;')
            ->and(File::get(base_path('routes/web.php')))->toContain("Route::noerd('zzgen/settings', NoerdSettingsDefinition::class);");
    });

    it('is refused when it is none of this project', function (string $model, string $error): void {
        $this->artisan('noerd:make-resource', ['model' => $model, '--app' => 'zzgen', '--no-interaction' => true])
            ->expectsOutputToContain($error)
            ->assertFailed()
            ->run();

        expect(app_path())->not->toBeDirectory();
    })->with([
        'an unknown name' => ['ZzNobody', 'No model class found for "ZzNobody"'],
        'an unknown class' => ['App\\Models\\ZzNobody', 'does not exist'],
        'no model' => [MakeDashboardCommand::class, 'is not an Eloquent Model'],
    ]);

    it('is refused without a table that has columns to show', function (): void {
        $arguments = ['model' => ZzGeneratedThing::class, '--app' => 'zzgen', '--no-interaction' => true];
        $this->artisan('noerd:make-resource', $arguments)->assertFailed()->run();

        Schema::create('zz_generated_things', fn(Blueprint $table) => $table->id());
        $this->artisan('noerd:make-resource', $arguments)->expectsOutput('No columns found after filtering.')->assertFailed()->run();

        expect(app_path())->not->toBeDirectory();
    });

    it('keeps the resource it has in another class', function (): void {
        app(ResourceDirectory::class)->addNamespace(ResourceNamespace::of(['ZzOtherAppResource' => ['model' => NoerdApp::class, 'list' => 'zzother::noerd-apps-list']]));

        expect(Artisan::call('noerd:make-resource', ['model' => NoerdApp::class, '--app' => 'zzgen', '--no-interaction' => true]))->toBe(0)
            ->and(Artisan::output())->toContain('already has the resource [zz_other_app]')
            ->and(app_path())->not->toBeDirectory()
            ->and(File::get(base_path('routes/web.php')))->toContain("Route::noerd('zzgen/noerd-apps', ZzOtherAppResource::class);");
    });

    it('is reported with what it lacks to belong to a tenant', function (): void {
        Artisan::call('noerd:make-resource', ['model' => NoerdApp::class, '--app' => 'zzgen', '--no-interaction' => true]);

        expect(Artisan::output())->toContain('NoerdModel')->toContain("foreignId('tenant_id')");
    });
});

describe('the app', function (): void {
    it('is one of the modules in a project that works with them', function (): void {
        $module = $this->addProjectModule('zzgenmod', 'Noerd\\Zzgenmod\\');
        File::ensureDirectoryExists("{$this->projectPath}/app-modules/zz-foreign");

        $this->artisan('noerd:make-dashboard')
            ->expectsChoice('Which module should this resource belong to?', 'zzgenmod', ['zzgenmod'])
            ->assertSuccessful()
            ->run();

        expect("{$module}/src/Dashboards/ZzgenmodDashboard.php")->toBeFile();
    });

    describe('of a project without modules', function (): void {
        beforeEach(function (): void {
            config(['noerd.generators.search_modules' => false]);
            NoerdApp::query()->delete();
        });

        it('is needed', function (string $command, array $arguments): void {
            $this->artisan($command, $arguments)->expectsOutput('No active apps found in noerd_apps.')->assertFailed()->run();
        })->with([
            'dashboard' => ['noerd:make-dashboard', []],
            'custom page' => ['noerd:make-custom-page', ['name' => 'stock-report']],
        ]);

        it('is not asked for while there is one', function (): void {
            $this->addProjectModule('zzgen', 'Noerd\\Zzgen\\');
            NoerdApp::factory()->create(['name' => 'ZZGEN', 'is_active' => true]);

            $this->artisan('noerd:make-dashboard')->assertSuccessful()->run();

            expect(app_path('Dashboards/ZzgenDashboard.php'))->toBeFile();
        });

        it('is asked for while there are several, and gets a navigation', function (): void {
            NoerdApp::factory()->create(['name' => 'ZZGEN', 'title' => 'Zz Generated', 'is_active' => true]);
            NoerdApp::factory()->create(['name' => 'ZZOTHER', 'title' => 'Zz Other', 'is_active' => true]);
            $navigation = "blocks:\n  - title: Overview\n    entries:\n      - title: Dashboard\n        route: zzgen\n        icon: house\n";

            $this->artisan('noerd:make-dashboard')
                ->expectsQuestion('Which app should this resource belong to?', 'ZZGEN')
                ->expectsConfirmation('Add the navigation entry Dashboard (zzgen) to zzgen/navigation.yml?', 'yes')
                ->assertSuccessful()
                ->run();

            expect(Yaml::parseFile(appConfigsPath('zzgen/dashboards/zzgen-dashboard.yml'))['title'])->toBe('Zz Generated')
                ->and(File::get(appConfigsPath('zzgen/navigation.yml')))->toBe($navigation);
        });
    });
});
