<?php

declare(strict_types=1);

use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\PendingCommand;
use Noerd\Events\TenantAppAssigned;
use Noerd\Helpers\ModuleInstallContext;
use Noerd\Helpers\ProvisioningMigration;
use Noerd\Models\NoerdApp;
use Noerd\Models\NoerdTenant;
use Noerd\Tests\Support\InstallsFixtureModule;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** Needs an app without an install command of its own. */
class ZzRequiredHostInstallCommand extends Command
{
    use InstallsFixtureModule;

    /** @var list<string> */
    public static array $hiddenApps = [];

    protected $signature = 'noerd:install-zz-required-host';

    protected function getModuleKey(): string
    {
        return 'zz-required-host';
    }

    protected function getRequiredAppKeys(): array
    {
        return ['ZZ-REQUIRED-DEP'];
    }

    protected function getHiddenRequiredAppKeys(): array
    {
        return self::$hiddenApps;
    }
}

class ZzRequiredDepInstallCommand extends Command
{
    use InstallsFixtureModule;

    protected $signature = 'noerd:install-zz-required-dep';

    protected function getModuleKey(): string
    {
        return 'zz-required-dep';
    }
}

/** Needs a module, installed by its own command. */
class ZzRequiredParentInstallCommand extends Command
{
    use InstallsFixtureModule;

    protected $signature = 'noerd:install-zz-required-parent';

    protected function getModuleKey(): string
    {
        return 'zz-required-parent';
    }

    protected function getRequiredModules(): array
    {
        return ['ZZ-REQUIRED-DEP' => 'noerd:install-zz-required-dep'];
    }
}

/**
 * Answer the prompts of the installation so that it writes the migration for one tenant.
 */
function zzInstallForTenant(object $test, NoerdTenant $tenant, string $moduleKey = 'zz-required-host'): PendingCommand
{
    $appKey = mb_strtoupper($moduleKey);

    return $test->artisan("noerd:install-{$moduleKey}", ['--force' => true])
        ->expectsQuestion('App title', Str::headline($moduleKey))
        ->expectsConfirmation('Would you like to write a migration that assigns the app to tenants?', 'yes')
        ->expectsQuestion("Which tenants should get '{$appKey}'?", 'some')
        ->expectsQuestion("Which tenants should '{$appKey}' be assigned to?", [$tenant->id])
        ->expectsConfirmation('Would you like to run php artisan migrate now?', 'no')
        ->expectsConfirmation('Would you like to run "npm run build" to compile frontend assets?', 'no');
}

function zzRunWrittenMigration(object $test): string
{
    $file = (string) last(ProvisioningMigration::written());
    $test->artisan('migrate', ['--path' => $file, '--realpath' => true])->assertSuccessful();

    return $file;
}

beforeEach(function (): void {
    ModuleInstallContext::reset();
    ZzRequiredHostInstallCommand::$hiddenApps = [];

    $this->dependency = new ZzRequiredDepInstallCommand();
    $this->tenantAppNames = fn(NoerdTenant $tenant): array => $tenant->tenantApps()->pluck('name')->sort()->values()->all();

    foreach ([new ZzRequiredHostInstallCommand(), $this->dependency, new ZzRequiredParentInstallCommand()] as $command) {
        $command->shipModule();
        $this->app[Kernel::class]->registerCommand($command);
    }

    $this->tenantA = NoerdTenant::factory()->create(['name' => 'Zz Tenant A']);
    $this->tenantB = NoerdTenant::factory()->create(['name' => 'Zz Tenant B']);
});

afterEach(function (): void {
    ModuleInstallContext::reset();
    forgetWrittenProvisioningMigrations();

    File::deleteDirectory(base_path('tests-tmp'));

    foreach (['zz-required-host', 'zz-required-dep', 'zz-required-parent'] as $moduleKey) {
        File::deleteDirectory(appConfigsPath($moduleKey));
    }
});

describe('a required app', function (): void {
    it('is assigned to the tenants the module is assigned to', function (): void {
        $this->dependency->registerApp();

        zzInstallForTenant($this, $this->tenantA)->assertSuccessful();
        zzRunWrittenMigration($this);

        expect(($this->tenantAppNames)($this->tenantA))->toBe(['ZZ-REQUIRED-DEP', 'ZZ-REQUIRED-HOST'])
            ->and(($this->tenantAppNames)($this->tenantB))->toBe([]);
    });

    it('is attached hidden when the module names it as hidden', function (): void {
        $this->dependency->registerApp();
        ZzRequiredHostInstallCommand::$hiddenApps = ['ZZ-REQUIRED-DEP'];

        zzInstallForTenant($this, $this->tenantA)->assertSuccessful();
        zzRunWrittenMigration($this);

        $hidden = $this->tenantA->tenantApps()->get()->mapWithKeys(fn(NoerdApp $app): array => [$app->name => (bool) $app->pivot->is_hidden])->all();

        expect($hidden)->toEqualCanonicalizing(['ZZ-REQUIRED-DEP' => true, 'ZZ-REQUIRED-HOST' => false]);
    });

    it('stays assigned when the migration is rolled back', function (): void {
        $this->tenantB->assignApp($this->dependency->registerApp());

        zzInstallForTenant($this, $this->tenantA)->assertSuccessful();
        $file = zzRunWrittenMigration($this);
        $this->artisan('migrate:rollback', ['--path' => $file, '--realpath' => true])->assertSuccessful();

        expect(($this->tenantAppNames)($this->tenantA))->toBe(['ZZ-REQUIRED-DEP'])
            ->and(($this->tenantAppNames)($this->tenantB))->toBe(['ZZ-REQUIRED-DEP']);
    });

    it('is announced like any other assigned app', function (): void {
        $this->dependency->registerApp();
        zzInstallForTenant($this, $this->tenantA)->assertSuccessful();
        Event::fake([TenantAppAssigned::class]);

        zzRunWrittenMigration($this);

        Event::assertDispatched(
            TenantAppAssigned::class,
            fn(TenantAppAssigned $event): bool => $event->appName === 'ZZ-REQUIRED-DEP' && $event->tenantId === $this->tenantA->id,
        );
    });

    it('is skipped with a warning while it is not installed', function (): void {
        zzInstallForTenant($this, $this->tenantA)
            ->expectsOutputToContain("Required app 'ZZ-REQUIRED-DEP' is not installed")
            ->assertSuccessful();

        zzRunWrittenMigration($this);

        expect(($this->tenantAppNames)($this->tenantA))->toBe(['ZZ-REQUIRED-HOST']);
    });
});

describe('a required module', function (): void {
    it('is installed first and assigned in the same migration', function (): void {
        zzInstallForTenant($this, $this->tenantA, 'zz-required-parent')
            ->expectsOutputToContain('Zz Required Parent requires ZZ-REQUIRED-DEP, running noerd:install-zz-required-dep')
            ->assertSuccessful();

        zzRunWrittenMigration($this);

        expect(($this->tenantAppNames)($this->tenantA))->toBe(['ZZ-REQUIRED-DEP', 'ZZ-REQUIRED-PARENT'])
            ->and(File::isDirectory(appConfigsPath('zz-required-dep')))->toBeTrue();
    });

    it('is not installed twice', function (): void {
        $this->dependency->registerApp();

        zzInstallForTenant($this, $this->tenantA, 'zz-required-parent')
            ->doesntExpectOutputToContain('running noerd:install-zz-required-dep')
            ->assertSuccessful();
    });

    it('asks nothing, assigns nobody and prints no closing callout', function (): void {
        ModuleInstallContext::asDependency(function (): void {
            $this->artisan('noerd:install-zz-required-dep')
                ->expectsOutputToContain("Tenant assignment for 'Zz Required Dep' follows the app that requires it.")
                ->doesntExpectOutputToContain('Zz Required Dep is ready')
                ->assertSuccessful();
        });

        $app = NoerdApp::query()->where('name', 'ZZ-REQUIRED-DEP')->sole();

        expect($app->title)->toBe('Zz Required Dep')
            ->and($app->tenants()->count())->toBe(0);
    });

    it('counts as a dependency only while its installation runs', function (): void {
        $inside = ModuleInstallContext::asDependency(fn(): bool => ModuleInstallContext::isDependencyInstall());

        expect($inside)->toBeTrue()
            ->and(fn() => ModuleInstallContext::asDependency(fn() => throw new RuntimeException('Zz')))->toThrow(RuntimeException::class)
            ->and(ModuleInstallContext::isDependencyInstall())->toBeFalse();
    });
});

it('closes with the address of the app', function (bool $registered): void {
    if ($registered) {
        Route::get('/zz-required-host-page', fn(): string => '')->name('zz-required-host');
        Route::getRoutes()->refreshNameLookups();
    }

    zzInstallForTenant($this, $this->tenantA)
        ->expectsOutputToContain('Zz Required Host is ready')
        ->expectsOutputToContain($registered ? '/zz-required-host-page' : route('noerd.apps', absolute: false))
        ->assertSuccessful();
})->with([
    'its own page' => [true],
    'the apps page while its route is not registered' => [false],
]);
