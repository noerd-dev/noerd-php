<?php

declare(strict_types=1);

use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel;
use Noerd\Commands\Concerns\RequiresNoerdInstallation;
use Noerd\Helpers\ModuleInstallContext;
use Noerd\Tests\TestCase;

uses(TestCase::class);

/** Stands in for noerd:install with the options the real command declares. */
class ZzFakeNoerdInstallCommand extends Command
{
    /** @var list<array<string, bool>> */
    public static array $runs = [];

    public static bool $installed = false;

    public static bool $completes = true;

    protected $signature = 'noerd:install {--force} {--migrate} {--build} {--modules}';

    public function handle(): int
    {
        self::$runs[] = [
            'force' => (bool) $this->option('force'),
            'migrate' => (bool) $this->option('migrate'),
            'build' => (bool) $this->option('build'),
            'asDependency' => ModuleInstallContext::isDependencyInstall(),
        ];
        self::$installed = self::$completes;

        return self::SUCCESS;
    }
}

class ZzBaseFixtureInstallCommand extends Command
{
    use RequiresNoerdInstallation;

    protected $signature = 'noerd:install-zz-base-fixture {--force} {--migrate} {--zz-own}';

    public function handle(): int
    {
        if (! $this->ensureNoerdInstalled()) {
            return self::FAILURE;
        }

        $this->info('module installed');

        return self::SUCCESS;
    }

    protected function isNoerdInstalled(): bool
    {
        return ZzFakeNoerdInstallCommand::$installed;
    }
}

class ZzBaseFixtureUpdateCommand extends ZzBaseFixtureInstallCommand
{
    protected $signature = 'noerd:update-zz-base-fixture';
}

beforeEach(function (): void {
    ZzFakeNoerdInstallCommand::$runs = [];
    ZzFakeNoerdInstallCommand::$installed = false;
    ZzFakeNoerdInstallCommand::$completes = true;

    $kernel = $this->app[Kernel::class];
    $kernel->registerCommand(new ZzFakeNoerdInstallCommand());
    $kernel->registerCommand(new ZzBaseFixtureInstallCommand());
    $kernel->registerCommand(new ZzBaseFixtureUpdateCommand());
});

it('installs the missing base as a dependency and continues with the module', function (): void {
    $this->artisan('noerd:install-zz-base-fixture')
        ->expectsOutputToContain('running "php artisan noerd:install" first')
        ->expectsOutputToContain('module installed')
        ->assertSuccessful();

    expect(ZzFakeNoerdInstallCommand::$runs)->toBe([
        ['force' => false, 'migrate' => false, 'build' => false, 'asDependency' => true],
    ]);
});

it('hands the options both commands know to noerd:install', function (): void {
    $this->artisan('noerd:install-zz-base-fixture', ['--force' => true, '--migrate' => true, '--zz-own' => true])->assertSuccessful();

    expect(ZzFakeNoerdInstallCommand::$runs)->toBe([
        ['force' => true, 'migrate' => true, 'build' => false, 'asDependency' => true],
    ]);
});

it('leaves an installed base alone', function (): void {
    ZzFakeNoerdInstallCommand::$installed = true;

    $this->artisan('noerd:install-zz-base-fixture')->assertSuccessful();

    expect(ZzFakeNoerdInstallCommand::$runs)->toBe([]);
});

it('fails and names the command to run when the base installation does not complete', function (): void {
    ZzFakeNoerdInstallCommand::$completes = false;

    $this->artisan('noerd:install-zz-base-fixture')
        ->expectsOutputToContain('The noerd base installation did not complete.')
        ->expectsOutputToContain('php artisan noerd:install')
        ->doesntExpectOutputToContain('module installed')
        ->assertFailed();
});

it('only asks for noerd:install in an update command', function (): void {
    $this->artisan('noerd:update-zz-base-fixture')
        ->expectsOutputToContain('Noerd base package has not been installed yet.')
        ->assertFailed();

    expect(ZzFakeNoerdInstallCommand::$runs)->toBe([]);
});
