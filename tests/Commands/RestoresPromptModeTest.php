<?php

declare(strict_types=1);

use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel;
use Laravel\Prompts\Prompt;
use Noerd\Commands\Concerns\InstallsNoerdModule;
use Noerd\Commands\Concerns\RestoresPromptMode;
use Noerd\Commands\MakeAppCommand;
use Noerd\Commands\NoerdInstallCommand;
use Noerd\Commands\NoerdUpdateCommand;
use Noerd\Tests\TestCase;

uses(TestCase::class);

/** Switches the prompts off, as a command called with --no-interaction does in a terminal. */
class ZzQuietSubCommand extends Command
{
    protected $signature = 'zz:quiet-sub';

    public function handle(): int
    {
        Prompt::interactive(false);

        return self::SUCCESS;
    }
}

class ZzPromptingCommand extends Command
{
    use RestoresPromptMode;

    public static ?bool $interactiveAfterCall = null;

    protected $signature = 'zz:prompting';

    public function handle(): int
    {
        $this->call('zz:quiet-sub', ['--no-interaction' => true]);
        self::$interactiveAfterCall = Closure::bind(fn(): bool => Prompt::$interactive, null, Prompt::class)();

        return self::SUCCESS;
    }
}

beforeEach(function (): void {
    $this->app[Kernel::class]->registerCommand(new ZzQuietSubCommand());
    $this->app[Kernel::class]->registerCommand(new ZzPromptingCommand());
});

afterEach(function (): void {
    Prompt::interactive(true);
});

it('asks after a command it called without interaction', function (): void {
    $this->artisan('zz:prompting')->assertSuccessful();

    expect(ZzPromptingCommand::$interactiveAfterCall)->toBeTrue();
});

it('is part of every command that calls others before it asks', function (string $class): void {
    $traits = trait_exists($class) ? trait_uses_recursive($class) : class_uses_recursive($class);

    expect($traits)->toContain(RestoresPromptMode::class);
})->with([
    'noerd:install' => [NoerdInstallCommand::class],
    'noerd:update' => [NoerdUpdateCommand::class],
    'noerd:make-app' => [MakeAppCommand::class],
    'noerd:install-{module}' => [InstallsNoerdModule::class],
]);
