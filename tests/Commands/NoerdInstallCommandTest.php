<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Noerd\Commands\NoerdInstallCommand;
use Noerd\Helpers\ModuleInstallContext;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** Runs one step of the installer; other commands are recorded, never called. */
class ZzInstallStepCommand extends NoerdInstallCommand
{
    /** @var list<array{command: string, arguments: array<string, mixed>}> */
    public static array $calledCommands = [];

    public static int $exitCodeOfCalls = self::SUCCESS;

    protected $signature = 'test:noerd-install {step} {--force} {--migrate} {--build}';

    public function handle(): int
    {
        return $this->{$this->argument('step')}() === false ? self::FAILURE : self::SUCCESS;
    }

    public function call($command, array $arguments = [])
    {
        static::$calledCommands[] = ['command' => $command, 'arguments' => $arguments];

        return static::$exitCodeOfCalls;
    }
}

/** The whole installer without the steps that write files or migrate. */
class ZzInstallFrontendCommand extends NoerdInstallCommand
{
    protected $signature = 'test:noerd-install-frontend {--build}';

    protected function askUsesModules(): ?bool
    {
        return null;
    }

    protected function publishNoerdContent(): bool
    {
        return true;
    }

    protected function writeEnvExample(): void {}

    protected function runMigrationsAndSetupAdmin(): bool
    {
        return true;
    }

    protected function setUpHostFrontend(): void
    {
        $this->missingFrontendPackages = ['zz-tooling'];
    }
}

beforeEach(function (): void {
    ZzInstallStepCommand::$calledCommands = [];
    ZzInstallStepCommand::$exitCodeOfCalls = 0;

    $this->app[Kernel::class]->registerCommand(new ZzInstallStepCommand());
    $this->app[Kernel::class]->registerCommand(new ZzInstallFrontendCommand());
});

describe('migrations and administrator', function (): void {
    beforeEach(function (): void {
        $this->runStep = fn(array $options = []) => $this->artisan('test:noerd-install', ['step' => 'runMigrationsAndSetupAdmin', ...$options]);
    });

    it('asks before it migrates', function (): void {
        ($this->runStep)()
            ->expectsConfirmation('Run the migrations now?', 'no')
            ->assertSuccessful();

        expect(ZzInstallStepCommand::$calledCommands)->toBe([]);
    });

    it('skips the migrations in a non-interactive run', function (): void {
        ($this->runStep)(['--no-interaction' => true])
            ->expectsOutputToContain('Non-interactive run: skipping migrations. Pass --migrate to run them.')
            ->assertSuccessful();

        expect(ZzInstallStepCommand::$calledCommands)->toBe([]);
    });

    it('migrates without a question with --migrate and skips the administrator in a non-interactive run', function (): void {
        NoerdTenant::factory()->create();

        ($this->runStep)(['--migrate' => true, '--no-interaction' => true])
            ->expectsOutputToContain('Non-interactive run: skipping admin setup.')
            ->assertSuccessful();

        expect(ZzInstallStepCommand::$calledCommands)->toBe([
            ['command' => 'migrate', 'arguments' => ['--force' => true, '--no-interaction' => true]],
        ]);
    });

    it('fails without a tenant when the migration fails', function (): void {
        ZzInstallStepCommand::$exitCodeOfCalls = 1;

        ($this->runStep)(['--migrate' => true])
            ->expectsOutputToContain('php artisan migrate failed')
            ->assertFailed();

        expect(array_column(ZzInstallStepCommand::$calledCommands, 'command'))->toBe(['migrate'])
            ->and(NoerdTenant::query()->exists())->toBeFalse();
    });

    it('offers to create the first administrator as a super admin', function (string $answer, array $commands): void {
        NoerdTenant::factory()->create();

        ($this->runStep)(['--migrate' => true])
            ->expectsConfirmation('Would you like to create an admin user now?', $answer)
            ->assertSuccessful();

        expect(array_slice(ZzInstallStepCommand::$calledCommands, 1))->toBe($commands);
    })->with([
        'accepted' => ['yes', [['command' => 'noerd:admin', 'arguments' => ['--super-admin' => true]]]],
        'declined' => ['no', []],
    ]);

    it('offers no administrator while there are users', function (): void {
        NoerdTenant::factory()->create();
        NoerdUser::factory()->create();

        ($this->runStep)(['--migrate' => true])
            ->expectsOutputToContain('Users already exist, skipping.')
            ->assertSuccessful();

        expect(array_column(ZzInstallStepCommand::$calledCommands, 'command'))->toBe(['migrate']);
    });
});

describe('the end of the installation', function (): void {
    it('closes with the address of the apps page', function (): void {
        config(['app.url' => 'https://example.test']);
        Process::fake();

        $this->artisan('test:noerd-install-frontend', ['--build' => true])
            ->expectsOutputToContain('Application ready')
            ->expectsOutputToContain('https://example.test' . route('noerd.apps', absolute: false))
            ->assertSuccessful();
    });

    it('fails when npm fails', function (string $failing, int $commands, string $reason): void {
        $ran = 0;
        Process::fake(function (PendingProcess $process) use ($failing, &$ran) {
            $ran++;

            return str_contains(implode(' ', (array) $process->command), $failing)
                ? Process::result(errorOutput: 'zz npm error', exitCode: 1)
                : Process::result();
        });

        $this->artisan('test:noerd-install-frontend', ['--build' => true])
            ->expectsOutputToContain($reason)
            ->expectsOutputToContain('its frontend is not built')
            ->doesntExpectOutputToContain('Application ready')
            ->assertFailed();

        expect($ran)->toBe($commands);
    })->with([
        'installing the packages' => ['npm install', 1, 'zz npm error'],
        'building' => ['npm run build', 2, 'npm run build finished with errors'],
    ]);

    it('leaves the closing callout to the module it is installed for', function (): void {
        ModuleInstallContext::asDependency(function (): void {
            $this->artisan('test:noerd-install', ['step' => 'displayApplicationReady'])
                ->doesntExpectOutputToContain('Application ready')
                ->assertSuccessful();
        });
    });
});

describe('config/noerd.php', function (): void {
    beforeEach(function (): void {
        $this->shippedPath = dirname(__DIR__, 2) . '/config/noerd.php';
        $this->configPath = base_path('config/noerd.php');
        $this->configBefore = File::exists($this->configPath) ? File::get($this->configPath) : null;

        $this->publishConfig = fn(array $options = []) => $this->artisan('test:noerd-install', ['step' => 'publishNoerdConfig', ...$options]);
    });

    afterEach(function (): void {
        $this->configBefore === null ? File::delete($this->configPath) : File::put($this->configPath, $this->configBefore);
    });

    it('is published when there is none', function (): void {
        File::delete($this->configPath);

        ($this->publishConfig)()->assertSuccessful();

        expect(File::get($this->configPath))->toBe(File::get($this->shippedPath));
    });

    it('is never overwritten, not even with --force', function (): void {
        $config = "<?php\n\nreturn ['routes' => ['prefix' => 'custom']];\n";
        File::put($this->configPath, $config);

        ($this->publishConfig)(['--force' => true])
            ->expectsOutputToContain('is never overwritten')
            ->assertSuccessful();

        expect(File::get($this->configPath))->toBe($config);
    });

    it('names the keys it lacks and the keys the package does not read', function (): void {
        $config = require $this->shippedPath;
        unset($config['features']['username_login']);
        $config['zz_unknown'] = true;
        File::put($this->configPath, '<?php return ' . var_export($config, true) . ';');

        ($this->publishConfig)()
            ->expectsOutputToContain('missing new keys: features.username_login')
            ->expectsOutputToContain('does not read: zz_unknown')
            ->assertSuccessful();
    });

    it('is left untouched with the reason', function (?string $config, string $reason): void {
        $config ??= File::get($this->shippedPath);
        File::put($this->configPath, $config);

        ($this->publishConfig)()
            ->expectsOutputToContain($reason)
            ->assertSuccessful();

        expect(File::get($this->configPath))->toBe($config);
    })->with([
        'every key declared' => [null, 'declares every key'],
        'no array' => ["<?php\n\nreturn 'zz';\n", 'does not return an array'],
        'an error' => ["<?php\n\nthrow new RuntimeException('Zz');\n", 'cannot be evaluated'],
    ]);
});
