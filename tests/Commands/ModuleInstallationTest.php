<?php

declare(strict_types=1);

use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Testing\PendingCommand;
use Noerd\Helpers\ProvisioningMigration;
use Noerd\Models\NoerdApp;
use Noerd\Models\NoerdTenant;
use Noerd\Tests\Support\InstallsFixtureModule;
use Noerd\Tests\TestCase;
use Symfony\Component\Yaml\Yaml;

uses(TestCase::class, RefreshDatabase::class);

const ZZ_MODULE_KEY = 'zz-install-fixture';

const ZZ_MODULE_APP_KEY = 'ZZ-INSTALL-FIXTURE';

const ZZ_MODULE_INSTALL = 'noerd:install-' . ZZ_MODULE_KEY;

class ZzModuleInstallFixtureCommand extends Command
{
    use InstallsFixtureModule;

    public static int $setupCalls = 0;

    protected $signature = ZZ_MODULE_INSTALL;

    protected function getModuleKey(): string
    {
        return ZZ_MODULE_KEY;
    }

    protected function ensureModuleSetup(): void
    {
        static::$setupCalls++;
    }
}

function zzModuleInstall(object $test, string $build = 'no'): PendingCommand
{
    return $test->artisan(ZZ_MODULE_INSTALL, ['--force' => true])
        ->expectsQuestion('App title', 'Zz Install Fixture')
        ->expectsConfirmation('Would you like to write a migration that assigns the app to tenants?', 'no')
        ->expectsConfirmation('Would you like to run php artisan migrate now?', 'no')
        ->expectsConfirmation('Would you like to run "npm run build" to compile frontend assets?', $build);
}

beforeEach(function (): void {
    ZzModuleInstallFixtureCommand::$setupCalls = 0;

    $this->command = new ZzModuleInstallFixtureCommand();
    $this->command->shipModule();
    $this->moduleRoot = base_path('tests-tmp/module');
    $this->sourceDir = $this->moduleRoot . '/app-configs/' . ZZ_MODULE_KEY;
    $this->app[Kernel::class]->registerCommand($this->command);
});

afterEach(function (): void {
    File::deleteDirectory(base_path('tests-tmp'));
    File::deleteDirectory(appConfigsPath(ZZ_MODULE_KEY));
    forgetWrittenProvisioningMigrations();
});

describe('installation', function (): void {
    it('registers the tenant app of a module without a migration stub', function (): void {
        zzModuleInstall($this)->assertSuccessful();

        $app = NoerdApp::query()->where('name', ZZ_MODULE_APP_KEY)->sole();

        expect($app->title)->toBe('Zz Install Fixture')
            ->and($app->route)->toBe(ZZ_MODULE_KEY)
            ->and($app->is_active)->toBeTrue();
    });

    it('creates the folders every app has and keeps the empty ones in version control', function (): void {
        File::ensureDirectoryExists($this->sourceDir . '/settings');
        File::put($this->sourceDir . '/settings/zz-fixture-settings.yml', "title: Zz Settings\n");

        zzModuleInstall($this)->assertSuccessful();

        $targetDir = appConfigsPath(ZZ_MODULE_KEY);

        expect(File::exists($targetDir . '/lists/.gitkeep'))->toBeTrue()
            ->and(File::exists($targetDir . '/details/.gitkeep'))->toBeTrue()
            ->and(File::exists($targetDir . '/settings/.gitkeep'))->toBeFalse()
            ->and(File::exists($targetDir . '/settings/zz-fixture-settings.yml'))->toBeTrue();
    });

    it('fails when the frontend build fails', function (): void {
        Process::fake(['*' => Process::result(errorOutput: 'zz npm error', exitCode: 1)]);

        zzModuleInstall($this, build: 'yes')
            ->expectsOutputToContain('Zz Install Fixture is installed, but the frontend is not built.')
            ->assertFailed();
    });
});

describe('agent guidelines', function (): void {
    beforeEach(function (): void {
        $this->boostJson = base_path('boost.json');
        $this->boostJsonBefore = File::exists($this->boostJson) ? File::get($this->boostJson) : null;
    });

    afterEach(function (): void {
        $this->boostJsonBefore === null ? File::delete($this->boostJson) : File::put($this->boostJson, $this->boostJsonBefore);
    });

    it('registers a module that ships a guideline in boost.json', function (): void {
        File::put($this->boostJson, json_encode(['packages' => ['zz/other'], 'skills' => []]));
        File::put($this->moduleRoot . '/composer.json', json_encode(['name' => 'zz/install-fixture']));
        File::ensureDirectoryExists($this->moduleRoot . '/resources/boost/guidelines');
        File::put($this->moduleRoot . '/resources/boost/guidelines/core.blade.php', "## Zz\n");

        zzModuleInstall($this)->assertSuccessful();

        expect(File::json($this->boostJson)['packages'])->toBe(['zz/other', 'zz/install-fixture']);
    });
});

describe('installation of a registered app', function (): void {
    it('publishes the missing app configs', function (bool $folderExists): void {
        $this->command->registerApp();

        if ($folderExists) {
            File::ensureDirectoryExists(appConfigsPath(ZZ_MODULE_KEY));
        }

        $this->artisan(ZZ_MODULE_INSTALL, ['--no-interaction' => true])
            ->expectsOutputToContain('is already installed. Running update instead...')
            ->assertSuccessful();

        expect(File::exists(appConfigsPath(ZZ_MODULE_KEY . '/navigation.yml')))->toBeTrue();
    })->with([
        'without the folder' => [false],
        'without the navigation' => [true],
    ]);

    it('keeps an edited list YAML and replaces it with --force', function (): void {
        $shipped = $this->sourceDir . '/lists/zz-install-things-list.yml';
        $copy = appConfigsPath(ZZ_MODULE_KEY . '/lists/zz-install-things-list.yml');
        File::ensureDirectoryExists(dirname($shipped));
        File::put($shipped, "title: Shipped\n");

        $this->command->registerApp();
        $this->artisan(ZZ_MODULE_INSTALL, ['--no-interaction' => true])->assertSuccessful();
        expect(File::get($copy))->toBe("title: Shipped\n");

        File::put($copy, "title: Edited\n");
        // The mocked console refuses the question a non-interactive run answers with its default.
        expect(Artisan::call(ZZ_MODULE_INSTALL, ['--no-interaction' => true]))->toBe(Command::SUCCESS)
            ->and(File::get($copy))->toBe("title: Edited\n");

        $this->artisan(ZZ_MODULE_INSTALL, ['--no-interaction' => true, '--force' => true])->assertSuccessful();
        expect(File::get($copy))->toBe("title: Shipped\n");
    });

    it('keeps the published navigation, also with --force, and replaces it with --reset-navigation', function (): void {
        $this->command->registerApp();
        $target = appConfigsPath(ZZ_MODULE_KEY . '/navigation.yml');
        File::ensureDirectoryExists(dirname($target));
        File::put($target, "- title: Edited\n");

        $this->artisan(ZZ_MODULE_INSTALL, ['--force' => true, '--no-interaction' => true])->assertSuccessful();
        expect(File::get($target))->toBe("- title: Edited\n");

        $this->artisan(ZZ_MODULE_INSTALL, ['--reset-navigation' => true, '--no-interaction' => true])->assertSuccessful();
        expect(Yaml::parse(File::get($target))[0]['title'])->toBe('Zz Install Fixture');
    });

    it('runs the setup steps of the module on installation and update', function (): void {
        zzModuleInstall($this)->assertSuccessful()->run();
        expect(ZzModuleInstallFixtureCommand::$setupCalls)->toBe(1);

        $this->artisan(ZZ_MODULE_INSTALL, ['--no-interaction' => true])->assertSuccessful()->run();
        expect(ZzModuleInstallFixtureCommand::$setupCalls)->toBe(2);
    });
});

describe('the migration that registers the app', function (): void {
    beforeEach(function (): void {
        $stubDir = $this->moduleRoot . '/app-configs/stubs';
        File::ensureDirectoryExists($stubDir);
        File::put($stubDir . '/add_' . ZZ_MODULE_KEY . '_tenant_app.php.stub', <<<'STUB'
            <?php

            use Illuminate\Database\Migrations\Migration;
            use Illuminate\Support\Facades\DB;

            return new class () extends Migration {
                public function up(): void
                {
                    DB::table('noerd_apps')->insertOrIgnore([
                        'title' => '{{APP_TITLE}}',
                        'name' => '{{APP_NAME}}',
                        'icon' => '{{APP_ICON}}',
                        'route' => '{{APP_ROUTE}}',
                        'is_active' => true,
                    ]);
                }
            };
            STUB);

        $this->publishedMigrations = fn(): array => File::glob(database_path('migrations/*_add_' . ZZ_MODULE_KEY . '_tenant_app.php'));
        File::delete(($this->publishedMigrations)());
    });

    afterEach(function (): void {
        File::delete(($this->publishedMigrations)());
    });

    it('is published on installation and left to the next migrate', function (): void {
        zzModuleInstall($this)->assertSuccessful();

        $published = ($this->publishedMigrations)();

        expect($published)->toHaveCount(1)
            ->and(NoerdApp::query()->where('name', ZZ_MODULE_APP_KEY)->count())->toBe(1)
            ->and(DB::table('migrations')->where('migration', basename($published[0], '.php'))->exists())->toBeFalse();
    });

    it('is published on update with the values of the registered app', function (): void {
        $this->command->registerApp()->update(['title' => "Zz Owner's Title"]);

        $this->artisan(ZZ_MODULE_INSTALL, ['--no-interaction' => true])
            ->expectsOutputToContain('Migration published')
            ->assertSuccessful();

        $published = ($this->publishedMigrations)();

        expect($published)->toHaveCount(1)
            ->and(basename($published[0]))->toBe('9000_01_01_000000_add_' . ZZ_MODULE_KEY . '_tenant_app.php');

        NoerdApp::query()->where('name', ZZ_MODULE_APP_KEY)->delete();
        (require $published[0])->up();

        expect(NoerdApp::query()->where('name', ZZ_MODULE_APP_KEY)->sole()->title)->toBe("Zz Owner's Title");
    });

    it('is published once', function (): void {
        $this->command->registerApp();

        $this->artisan(ZZ_MODULE_INSTALL, ['--no-interaction' => true])->assertSuccessful();
        $this->artisan(ZZ_MODULE_INSTALL, ['--no-interaction' => true])->assertSuccessful();

        expect(($this->publishedMigrations)())->toHaveCount(1);
    });
});

describe('tenant assignment', function (): void {
    beforeEach(function (): void {
        $this->command->registerApp();
        $this->tenantA = NoerdTenant::factory()->create(['name' => 'Zz A']);
        $this->tenantB = NoerdTenant::factory()->create(['name' => 'Zz B']);
        $this->assignedIds = fn(): array => NoerdApp::query()->where('name', ZZ_MODULE_APP_KEY)->sole()->tenants()->pluck('noerd_tenants.id')->sort()->values()->all();
        $writtenBefore = count(ProvisioningMigration::written());
        $this->writtenMigrations = fn(): array => array_slice(ProvisioningMigration::written(), $writtenBefore);
    });

    it('writes no migration in a non-interactive run without --tenant and names the command', function (): void {
        $this->artisan(ZZ_MODULE_INSTALL, ['--no-interaction' => true])
            ->expectsOutputToContain('no migration assigns')
            ->expectsOutputToContain('noerd:assign-apps-to-tenant')
            ->assertSuccessful();

        expect(($this->writtenMigrations)())->toBe([]);
    });

    it('writes a migration that assigns every tenant with --tenant=all', function (): void {
        $this->artisan(ZZ_MODULE_INSTALL, ['--no-interaction' => true, '--tenant' => ['all']])->assertSuccessful();

        $files = ($this->writtenMigrations)();

        expect($files)->toHaveCount(1)
            ->and(($this->assignedIds)())->toBe([]);

        $this->artisan('migrate', ['--path' => $files[0], '--realpath' => true])->assertSuccessful();

        expect(($this->assignedIds)())->toBe([$this->tenantA->id, $this->tenantB->id]);
    });

    it('writes the tenants of --tenant by their names', function (): void {
        $this->artisan(ZZ_MODULE_INSTALL, ['--no-interaction' => true, '--tenant' => [(string) $this->tenantB->id, 'Zz A']])->assertSuccessful();

        expect(File::get(($this->writtenMigrations)()[0]))->toContain("['Zz B', 'Zz A']");
    });

    it('writes no migration for a --tenant it cannot resolve', function (array $tenants): void {
        $this->artisan(ZZ_MODULE_INSTALL, ['--no-interaction' => true, '--tenant' => $tenants])
            ->expectsOutputToContain('No tenant with id 99999 on this system')
            ->run();

        expect(($this->writtenMigrations)())->toBe([]);
    })->with([
        'an unknown id' => [['99999']],
        'an unknown id next to a known name' => [['Zz A', '99999']],
    ]);

    it('writes no migration when the person chooses no tenant', function (): void {
        $this->artisan(ZZ_MODULE_INSTALL, ['--force' => true])
            ->expectsConfirmation('Would you like to write a migration that assigns the app to tenants?', 'yes')
            ->expectsQuestion("Which tenants should get '" . ZZ_MODULE_APP_KEY . "'?", 'some')
            ->expectsQuestion("Which tenants should '" . ZZ_MODULE_APP_KEY . "' be assigned to?", [])
            ->expectsOutputToContain('No tenant was chosen')
            ->assertSuccessful();

        expect(($this->writtenMigrations)())->toBe([]);
    });
});

describe('--scaffold', function (): void {
    it('asks only for the tenants and assigns the app to them at once', function (): void {
        $tenant = NoerdTenant::factory()->create(['name' => 'Zz Chosen']);
        NoerdTenant::factory()->create(['name' => 'Zz Other']);

        $this->artisan(ZZ_MODULE_INSTALL, ['--scaffold' => true])
            ->expectsQuestion("Which tenants should get '" . ZZ_MODULE_APP_KEY . "'?", 'some')
            ->expectsQuestion("Which tenants should '" . ZZ_MODULE_APP_KEY . "' be assigned to?", [$tenant->id])
            ->doesntExpectOutput('Installing Zz Install Fixture...')
            ->assertSuccessful();

        expect(NoerdApp::query()->where('name', ZZ_MODULE_APP_KEY)->sole()->tenants()->pluck('noerd_tenants.id')->all())->toBe([$tenant->id])
            ->and(File::get(last(ProvisioningMigration::written())))->toContain("['Zz Chosen']")
            ->and(File::exists(appConfigsPath(ZZ_MODULE_KEY . '/navigation.yml')))->toBeTrue();
    });
});
