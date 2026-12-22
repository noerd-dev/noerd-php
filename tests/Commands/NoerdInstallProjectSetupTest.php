<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Noerd\Commands\NoerdInstallCommand;
use Noerd\Models\NoerdApp;
use Noerd\Models\NoerdTenant;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** Runs one part of the installer; noerd:make-tenant creates a tenant, every other command does nothing. */
class ZzProjectSetupInstallCommand extends NoerdInstallCommand
{
    /** @var list<string> */
    public static array $calledCommands = [];

    protected $signature = 'test:noerd-install-setup {part} {--modules} {--migrate} {--force} {--build}';

    public function handle(): int
    {
        match ($this->argument('part')) {
            'env' => $this->writeEnvExample(),
            'tenant' => $this->runMigrationsAndSetupAdmin(),
            'modules' => $this->answerModules(),
        };

        return self::SUCCESS;
    }

    public function call($command, array $arguments = [])
    {
        static::$calledCommands[] = $command;

        if ($command === 'noerd:make-tenant') {
            NoerdTenant::factory()->create(['name' => 'Zz Asked']);
        }

        return self::SUCCESS;
    }

    protected function setupAdminUser(): void {}

    protected function getModuleRoot(): string
    {
        return File::isDirectory(base_path('zz-package')) ? base_path('zz-package') : parent::getModuleRoot();
    }

    private function answerModules(): void
    {
        $usesModules = $this->askUsesModules();

        $this->publishNoerdConfig();
        $this->applyUsesModules($usesModules);
    }
}

beforeEach(function (): void {
    $this->originalBasePath = $this->app->basePath();
    $this->hostPath = storage_path('framework/testing/zz-install-setup');
    $this->configPath = $this->hostPath . '/config/noerd.php';
    $this->shippedConfig = File::get(dirname(__DIR__, 2) . '/config/noerd.php');

    File::ensureDirectoryExists($this->hostPath . '/config');
    $this->app->setBasePath($this->hostPath);

    config(['noerd.tenants.enabled' => false, 'noerd.generators.search_modules' => false]);

    ZzProjectSetupInstallCommand::$calledCommands = [];
    $this->app[Kernel::class]->registerCommand(new ZzProjectSetupInstallCommand());
});

afterEach(function (): void {
    $this->app->setBasePath($this->originalBasePath);
    File::deleteDirectory($this->hostPath);
});

describe('the use of modules', function (): void {
    it('is asked on a fresh installation and written into its config', function (): void {
        $this->artisan('test:noerd-install-setup', ['part' => 'modules'])
            ->expectsConfirmation('Does this project use modules (app-modules)?', 'yes')
            ->assertSuccessful();

        expect((require $this->configPath)['generators']['search_modules'])->toBeTrue()
            ->and(config('noerd.generators.search_modules'))->toBeTrue();
    });

    it('is taken from --modules in a non-interactive run', function (array $options, bool $usesModules): void {
        $this->artisan('test:noerd-install-setup', ['part' => 'modules', '--no-interaction' => true, ...$options])->assertSuccessful();

        expect((require $this->configPath)['generators']['search_modules'])->toBe($usesModules);
    })->with([
        'with' => [['--modules' => true], true],
        'without' => [[], false],
    ]);

    it('is never switched in an existing config', function (): void {
        File::put($this->configPath, $this->shippedConfig);

        $this->artisan('test:noerd-install-setup', ['part' => 'modules', '--modules' => true])
            ->expectsOutputToContain('not switched by noerd:install')
            ->assertSuccessful();

        expect(File::get($this->configPath))->toBe($this->shippedConfig)
            ->and(config('noerd.generators.search_modules'))->toBeFalse();
    });

    it('is left to the person when the config does not declare it as a plain value', function (): void {
        File::ensureDirectoryExists($this->hostPath . '/zz-package/config');
        File::put($this->hostPath . '/zz-package/config/noerd.php', "<?php\n\nreturn ['generators' => ['search_modules' => env('ZZ_MODULES', false)]];\n");

        $this->artisan('test:noerd-install-setup', ['part' => 'modules', '--modules' => true])
            ->expectsOutputToContain('set it to true by hand')
            ->assertSuccessful();
    });
});

describe('the first tenant', function (): void {
    beforeEach(function (): void {
        $this->activeApp = NoerdApp::factory()->create(['is_active' => true]);
        $this->inactiveApp = NoerdApp::factory()->create(['is_active' => false]);
    });

    it('is created with every active app and not mentioned while there may be only one', function (): void {
        $this->artisan('test:noerd-install-setup', ['part' => 'tenant', '--migrate' => true])
            ->doesntExpectOutputToContain('Default')
            ->doesntExpectOutputToContain('tenant')
            ->assertSuccessful();

        $tenant = NoerdTenant::query()->sole();

        expect($tenant->name)->toBe('Default')
            ->and($tenant->tenantApps()->pluck('noerd_apps.id')->all())->toContain($this->activeApp->id)->not->toContain($this->inactiveApp->id)
            ->and(ZzProjectSetupInstallCommand::$calledCommands)->toBe(['migrate']);
    });

    it('is created by noerd:make-tenant and gets every active app while several are allowed', function (): void {
        config(['noerd.tenants.enabled' => true]);

        $this->artisan('test:noerd-install-setup', ['part' => 'tenant', '--migrate' => true])
            ->expectsOutputToContain("All apps auto-assigned to tenant 'Zz Asked'.")
            ->assertSuccessful();

        expect(NoerdTenant::query()->sole()->tenantApps()->pluck('noerd_apps.id')->all())->toContain($this->activeApp->id)->not->toContain($this->inactiveApp->id)
            ->and(ZzProjectSetupInstallCommand::$calledCommands)->toBe(['migrate', 'noerd:make-tenant']);
    });

    it('is not created when there is a tenant', function (): void {
        config(['noerd.tenants.enabled' => true]);
        NoerdTenant::factory()->create();

        $this->artisan('test:noerd-install-setup', ['part' => 'tenant', '--migrate' => true])
            ->expectsOutputToContain('Tenant(s) already exist, skipping.')
            ->assertSuccessful();

        expect(ZzProjectSetupInstallCommand::$calledCommands)->toBe(['migrate']);
    });
});

it('lists every NOERD_ variable of the config in .env.example once and keeps what the file names', function (): void {
    File::put($this->hostPath . '/.env.example', "APP_NAME=Laravel\nNOERD_LIST_OPEN_RECORDS=page\n# NOERD_THEME=compact\n");

    $this->artisan('test:noerd-install-setup', ['part' => 'env'])->expectsOutputToContain('NOERD_ variables to .env.example')->assertSuccessful();
    $this->artisan('test:noerd-install-setup', ['part' => 'env'])->doesntExpectOutputToContain('.env.example')->assertSuccessful();

    preg_match_all("/env\\('(NOERD_[A-Z0-9_]+)'/", $this->shippedConfig, $matches);
    $written = File::get($this->hostPath . '/.env.example');
    $repeatedOrMissing = array_filter(array_unique($matches[1]), fn(string $name): bool => preg_match_all('/^#? ?' . $name . '=/m', $written) !== 1);

    expect($matches[1])->not->toBeEmpty()
        ->and($repeatedOrMissing)->toBe([])
        ->and($written)->toStartWith("APP_NAME=Laravel\nNOERD_LIST_OPEN_RECORDS=page\n# NOERD_THEME=compact\n\n# noerd (config/noerd.php)\n");
});
