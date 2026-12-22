<?php

declare(strict_types=1);

use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Noerd\Commands\NoerdInstallCommand;
use Noerd\Helpers\ModuleInstallContext;
use Noerd\Tests\Support\InstallsFixtureModule;
use Noerd\Tests\TestCase;

uses(TestCase::class);

/** The npm steps of the base installer. */
class ZzNpmInstallProbeCommand extends NoerdInstallCommand
{
    protected $signature = 'noerd:install-zz-npm-probe {--build} {--migrate} {--force}';

    public function handle(): int
    {
        $this->missingFrontendPackages = ['zz-tooling'];
        $this->runNpmBuild();

        return $this->npmFailed ? self::FAILURE : self::SUCCESS;
    }
}

/** The npm steps at the end of a module installation. */
class ZzNpmModuleCommand extends Command
{
    use InstallsFixtureModule;

    protected $signature = 'noerd:install-zz-npm-module';

    public function handle(): int
    {
        $this->askForNpmBuild();

        return $this->npmFailed ? self::FAILURE : self::SUCCESS;
    }

    protected function getModuleKey(): string
    {
        return 'zz-npm-module';
    }
}

/** A module installation that ends before its npm steps. */
class ZzNpmFailingModuleCommand extends ZzNpmModuleCommand
{
    protected $signature = 'noerd:install-zz-npm-failing';

    public function handle(): int
    {
        $this->warnAboutDeferredNpm();

        return self::FAILURE;
    }
}

beforeEach(function (): void {
    ModuleInstallContext::reset();

    $this->failingNpmCommand = null;
    $this->npmCommands = [];

    Process::fake(function (PendingProcess $process) {
        $this->npmCommands[] = $command = implode(' ', (array) $process->command);

        return $command === $this->failingNpmCommand
            ? Process::result(errorOutput: 'zz npm error', exitCode: 1)
            : Process::result();
    });

    $kernel = $this->app[Kernel::class];
    $kernel->registerCommand(new ZzNpmInstallProbeCommand());
    $kernel->registerCommand(new ZzNpmModuleCommand());
    $kernel->registerCommand(new ZzNpmFailingModuleCommand());
});

afterEach(function (): void {
    ModuleInstallContext::reset();
});

it('installs the packages and builds at the end of a base installation', function (): void {
    $this->artisan('noerd:install-zz-npm-probe', ['--build' => true])
        ->expectsOutputToContain('NPM packages installed successfully.')
        ->expectsOutputToContain('Frontend assets compiled successfully!')
        ->assertSuccessful();

    expect($this->npmCommands)->toBe(['npm install zz-tooling --save-dev', 'npm run build'])
        ->and(ModuleInstallContext::hasDeferredNpm())->toBeFalse();
});

it('names the npm command to run by hand when it fails', function (string $failing, array $ran, string $hint): void {
    $this->failingNpmCommand = $failing;

    $this->artisan('noerd:install-zz-npm-probe', ['--build' => true])
        ->expectsOutputToContain($hint)
        ->assertFailed();

    expect($this->npmCommands)->toBe($ran);
})->with([
    'install' => [
        'npm install zz-tooling --save-dev',
        ['npm install zz-tooling --save-dev'],
        'You may need to run the following manually:',
    ],
    'build' => [
        'npm run build',
        ['npm install zz-tooling --save-dev', 'npm run build'],
        'npm run build finished with errors. You may need to run it manually.',
    ],
]);

it('hands the npm work over while the base is installed for a module', function (): void {
    ModuleInstallContext::asDependency(function (): void {
        $this->artisan('noerd:install-zz-npm-probe', ['--build' => true])
            ->expectsOutputToContain('runs once the module installation has finished')
            ->assertSuccessful();
    });

    expect($this->npmCommands)->toBe([])
        ->and(ModuleInstallContext::hasDeferredNpm())->toBeTrue();
});

it('installs the handed-over packages and builds once at the end of the module installation', function (): void {
    ModuleInstallContext::deferNpm(['zz-tooling'], build: true);

    $this->artisan('noerd:install-zz-npm-module')
        ->expectsConfirmation('Would you like to run "npm run build" to compile frontend assets?', 'yes')
        ->assertSuccessful();

    expect($this->npmCommands)->toBe(['npm install zz-tooling --save-dev', 'npm run build'])
        ->and(ModuleInstallContext::hasDeferredNpm())->toBeFalse();
});

it('offers no build after the handed-over packages failed to install', function (): void {
    ModuleInstallContext::deferNpm(['zz-tooling'], build: true);
    $this->failingNpmCommand = 'npm install zz-tooling --save-dev';

    $this->artisan('noerd:install-zz-npm-module')->assertFailed();

    expect($this->npmCommands)->toBe(['npm install zz-tooling --save-dev']);
});

it('drops the handed-over build when the person declines it', function (): void {
    ModuleInstallContext::deferNpm(['zz-tooling'], build: true);

    $this->artisan('noerd:install-zz-npm-module')
        ->expectsConfirmation('Would you like to run "npm run build" to compile frontend assets?', 'no')
        ->assertSuccessful();

    expect($this->npmCommands)->toBe(['npm install zz-tooling --save-dev'])
        ->and(ModuleInstallContext::hasDeferredNpm())->toBeFalse();
});

it('names the npm commands to run by hand when the module installation fails', function (): void {
    ModuleInstallContext::deferNpm(['zz-tooling'], build: true);

    $this->artisan('noerd:install-zz-npm-failing')
        ->expectsOutputToContain('npm install && npm run build')
        ->assertFailed();

    expect($this->npmCommands)->toBe([])
        ->and(ModuleInstallContext::hasDeferredNpm())->toBeFalse();
});

it('does not mention npm for a failed module installation without npm work', function (): void {
    $this->artisan('noerd:install-zz-npm-failing')
        ->doesntExpectOutputToContain('npm')
        ->assertFailed();
});
