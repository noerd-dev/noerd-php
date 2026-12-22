<?php

declare(strict_types=1);

use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Noerd\Commands\Concerns\InstallsNoerdModule;
use Noerd\Helpers\ModuleInstallContext;
use Noerd\Tests\TestCase;

uses(TestCase::class);

/** A module without a tenant app; it records its steps in the order they run. */
class ZzSupportInstallCommand extends Command
{
    use InstallsNoerdModule;

    /** @var list<string> */
    public static array $events = [];

    public static int $exitCodeOfCalls = Command::SUCCESS;

    protected $signature = 'noerd:install-zz-support';

    public function call($command, array $arguments = [])
    {
        static::$events[] = 'call:' . $command;

        return static::$exitCodeOfCalls;
    }

    protected function getModuleName(): string
    {
        return 'Zz Support';
    }

    protected function getModuleRoot(): string
    {
        return base_path('tests-tmp/zz-support');
    }

    protected function getConfigFiles(): array
    {
        return ['zz-support.php'];
    }

    protected function getAppConfigsDir(): ?string
    {
        return $this->getModuleRoot() . '/app-configs/zz-support';
    }

    protected function publishModuleExtras(bool $update): void
    {
        static::$events[] = 'extras';
    }

    protected function ensureModuleSetup(): void
    {
        static::$events[] = 'setup';
    }
}

class ZzSupportUpdateCommand extends ZzSupportInstallCommand
{
    protected $signature = 'noerd:update-zz-support';
}

beforeEach(function (): void {
    ModuleInstallContext::reset();
    ZzSupportInstallCommand::$events = [];
    ZzSupportInstallCommand::$exitCodeOfCalls = Command::SUCCESS;

    $root = base_path('tests-tmp/zz-support');

    foreach ([
        'config/zz-support.php' => "<?php\n\nreturn ['driver' => 'shipped', 'timeout' => 30];\n",
        'database/migrations/2026_01_01_000000_create_zz_things_table.php' => "<?php\n",
        'app-configs/zz-support/lists/zz-things-list.yml' => "title: Zz Things\n",
        'app-configs/setup/collections/zz_kinds.yml' => "title: Zz Kinds\n",
        'app-configs/setup/navigation.yml' => "- title: Zz Navigation\n",
    ] as $path => $content) {
        File::ensureDirectoryExists(dirname("{$root}/{$path}"));
        File::put("{$root}/{$path}", $content);
    }

    $this->configPath = config_path('zz-support.php');
    $this->collectionPath = appConfigsPath('setup/collections/zz_kinds.yml');

    $this->app[Kernel::class]->registerCommand(new ZzSupportInstallCommand());
    $this->app[Kernel::class]->registerCommand(new ZzSupportUpdateCommand());
});

afterEach(function (): void {
    ModuleInstallContext::reset();

    File::deleteDirectory(base_path('tests-tmp'));
    File::deleteDirectory(appConfigsPath('zz-support'));
    File::delete([$this->configPath, $this->collectionPath]);
});

describe('installation', function (): void {
    it('publishes what the module declares and leaves the setup navigation alone', function (): void {
        $navigation = File::get(appConfigsPath('setup/navigation.yml'));

        $this->artisan('noerd:install-zz-support', ['--no-interaction' => true])
            ->expectsOutputToContain('Zz Support successfully installed!')
            ->assertSuccessful();

        expect(File::get($this->configPath))->toContain("'shipped'")
            ->and(File::exists(appConfigsPath('zz-support/lists/zz-things-list.yml')))->toBeTrue()
            ->and(File::exists($this->collectionPath))->toBeTrue()
            ->and(File::get(appConfigsPath('setup/navigation.yml')))->toBe($navigation);
    });

    it('migrates between publishing and the setup steps', function (): void {
        $this->artisan('noerd:install-zz-support')
            ->expectsConfirmation('Would you like to run php artisan migrate now?', 'yes')
            ->assertSuccessful();

        expect(ZzSupportInstallCommand::$events)->toBe(['extras', 'call:migrate', 'setup']);
    });

    it('migrates in a non-interactive run only with --migrate', function (array $options, array $events): void {
        $this->artisan('noerd:install-zz-support', ['--no-interaction' => true, ...$options])->assertSuccessful();

        expect(ZzSupportInstallCommand::$events)->toBe($events);
    })->with([
        'without' => [[], ['extras', 'setup']],
        'with' => [['--migrate' => true], ['extras', 'call:migrate', 'setup']],
    ]);

    it('fails before the setup steps when the migration fails', function (): void {
        ZzSupportInstallCommand::$exitCodeOfCalls = Command::FAILURE;

        $this->artisan('noerd:install-zz-support', ['--no-interaction' => true, '--migrate' => true])
            ->expectsOutputToContain('php artisan migrate did not complete')
            ->assertFailed();

        expect(ZzSupportInstallCommand::$events)->toBe(['extras', 'call:migrate']);
    });

    it('offers no migration when the module ships none', function (): void {
        File::deleteDirectory(base_path('tests-tmp/zz-support/database'));

        $this->artisan('noerd:install-zz-support')->assertSuccessful();

        expect(ZzSupportInstallCommand::$events)->toBe(['extras', 'setup']);
    });

    it('asks nothing while it is installed as a dependency', function (): void {
        ModuleInstallContext::asDependency(function (): void {
            $this->artisan('noerd:install-zz-support')->assertSuccessful();
        });

        expect(ZzSupportInstallCommand::$events)->toBe(['extras', 'setup']);
    });

    it('keeps an existing config unless the person agrees or passes --force', function (): void {
        File::put($this->configPath, "<?php\n\nreturn ['driver' => 'host'];\n");

        $this->artisan('noerd:install-zz-support')
            ->expectsConfirmation('Config file config/zz-support.php already exists. Overwrite?', 'no')
            ->expectsConfirmation('Would you like to run php artisan migrate now?', 'no')
            ->assertSuccessful();

        expect(File::get($this->configPath))->toContain("'host'");

        $this->artisan('noerd:install-zz-support', ['--force' => true])
            ->expectsConfirmation('Would you like to run php artisan migrate now?', 'no')
            ->assertSuccessful();

        expect(File::get($this->configPath))->toContain("'shipped'");
    });
});

describe('npm work handed over by the base installation', function (): void {
    beforeEach(function (): void {
        File::deleteDirectory(base_path('tests-tmp/zz-support/database'));

        $this->npmExitCode = 0;
        Process::fake(function (PendingProcess $process) {
            ZzSupportInstallCommand::$events[] = implode(' ', (array) $process->command);

            return Process::result(exitCode: $this->npmExitCode);
        });
    });

    it('runs after the setup steps', function (): void {
        ModuleInstallContext::deferNpm(['zz-tooling@^1.0'], build: true);

        $this->artisan('noerd:install-zz-support')
            ->expectsConfirmation('Would you like to run "npm run build" to compile frontend assets?', 'yes')
            ->assertSuccessful();

        expect(ZzSupportInstallCommand::$events)->toBe(['extras', 'setup', 'npm install zz-tooling@^1.0 --save-dev', 'npm run build'])
            ->and(ModuleInstallContext::hasDeferredNpm())->toBeFalse();
    });

    it('fails the installation when it fails', function (): void {
        ModuleInstallContext::deferNpm(['zz-tooling@^1.0'], build: true);
        $this->npmExitCode = 1;

        $this->artisan('noerd:install-zz-support')
            ->expectsOutputToContain('Zz Support is installed, but the frontend is not built.')
            ->assertFailed();
    });

    it('is not mentioned when there is none', function (): void {
        $this->artisan('noerd:install-zz-support')
            ->doesntExpectOutputToContain('npm')
            ->assertSuccessful();
    });
});

describe('update', function (): void {
    it('publishes a missing config and runs the setup steps without migrating', function (): void {
        $this->artisan('noerd:update-zz-support')
            ->expectsOutputToContain('Zz Support updated!')
            ->assertSuccessful();

        expect(File::get($this->configPath))->toContain("'shipped'")
            ->and(ZzSupportInstallCommand::$events)->toBe(['extras', 'setup']);
    });

    it('keeps the config, also with --force, and names the keys it lacks', function (): void {
        File::put($this->configPath, "<?php\n\nreturn ['driver' => 'host'];\n");

        $this->artisan('noerd:update-zz-support', ['--force' => true])
            ->expectsOutputToContain('config/zz-support.php does not declare: timeout')
            ->assertSuccessful();

        expect(File::get($this->configPath))->toContain("'host'");
    });

    it('keeps edited setup YAML and replaces it with --force', function (): void {
        File::put($this->collectionPath, "title: Edited\n");

        $this->artisan('noerd:update-zz-support')->assertSuccessful();
        expect(File::get($this->collectionPath))->toBe("title: Edited\n");

        $this->artisan('noerd:update-zz-support', ['--force' => true])->assertSuccessful();
        expect(File::get($this->collectionPath))->toBe("title: Zz Kinds\n");
    });
});
