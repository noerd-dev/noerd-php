<?php

declare(strict_types=1);

use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel;
use Noerd\Commands\Concerns\HasModuleInstallation;
use Noerd\Commands\Concerns\InstallsNoerdModule;
use Noerd\Tests\TestCase;

uses(TestCase::class);

class ZzDefaultsInstallCommand extends Command
{
    use HasModuleInstallation;

    /** @var list<string> */
    public static array $ran = [];

    protected $signature = 'noerd:install-zz-defaults';

    protected $description = 'Fixture';

    protected function runModuleInstallation(): int
    {
        self::$ran[] = 'install:' . $this->getName();

        return Command::SUCCESS;
    }

    protected function runModuleUpdate(): int
    {
        self::$ran[] = 'update:' . $this->getName();

        return Command::SUCCESS;
    }

    protected function getModuleName(): string
    {
        return 'Zz Defaults';
    }

    protected function getModuleKey(): string
    {
        return 'zz-defaults';
    }

    protected function getAppIcon(): string
    {
        return 'lucide:box';
    }

    protected function getAppRoute(): string
    {
        return 'zz-defaults';
    }

    protected function getSourceDir(): string
    {
        return __DIR__ . '/zz-defaults/app-configs/zz-defaults';
    }
}

class ZzDefaultsUpdateCommand extends ZzDefaultsInstallCommand
{
    protected $signature = 'noerd:update-zz-defaults';
}

class ZzDefaultsOwnOptionCommand extends ZzDefaultsInstallCommand
{
    protected $signature = 'noerd:install-zz-own-option {--force : My own wording}';
}

class ZzDefaultsSupportCommand extends Command
{
    use InstallsNoerdModule;

    protected $signature = 'noerd:install-zz-support';

    protected function getModuleName(): string
    {
        return 'Zz Support';
    }
}

beforeEach(function (): void {
    ZzDefaultsInstallCommand::$ran = [];
});

it('installs or updates as the command name says', function (): void {
    $this->app[Kernel::class]->registerCommand(new ZzDefaultsInstallCommand());
    $this->app[Kernel::class]->registerCommand(new ZzDefaultsUpdateCommand());

    $this->artisan('noerd:install-zz-defaults')->assertSuccessful();
    $this->artisan('noerd:update-zz-defaults')->assertSuccessful();

    expect(ZzDefaultsInstallCommand::$ran)->toBe(['install:noerd:install-zz-defaults', 'update:noerd:update-zz-defaults']);
});

it('declares the shared options a signature lacks', function (): void {
    $options = fn(Command $command): array => array_keys($command->getDefinition()->getOptions());

    expect($options(new ZzDefaultsInstallCommand()))->toEqualCanonicalizing(['force', 'migrate', 'build', 'scaffold', 'reset-navigation', 'tenant'])
        ->and($options(new ZzDefaultsSupportCommand()))->toEqualCanonicalizing(['force', 'migrate']);
});

it('keeps an option the signature declares itself', function (): void {
    $definition = (new ZzDefaultsOwnOptionCommand())->getDefinition();

    expect($definition->getOption('force')->getDescription())->toBe('My own wording')
        ->and($definition->hasOption('migrate'))->toBeTrue();
});
