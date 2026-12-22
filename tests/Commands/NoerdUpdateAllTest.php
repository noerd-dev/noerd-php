<?php

declare(strict_types=1);

use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Noerd\Commands\NoerdUpdateAllCommand;
use Noerd\Tests\TestCase;

uses(TestCase::class);

/** Records its run; like a module's command it refuses an option it does not declare. */
class ZzRecordingUpdateCommand extends Command
{
    /** @var array<string, list<string>> command name => the options it was called with, in the order of the calls */
    public static array $runs = [];

    /**
     * @param  list<string>  $options
     */
    public function __construct(
        string $name,
        private readonly array $options = ['force'],
        private readonly int $exitCode = self::SUCCESS,
        private readonly bool $throws = false,
    ) {
        $this->signature = $name . implode('', array_map(fn(string $option): string => " {--{$option}}", $options));

        parent::__construct();
    }

    public function handle(): int
    {
        self::$runs[(string) $this->getName()] = array_values(array_filter($this->options, fn(string $option): bool => (bool) $this->option($option)));

        $this->info('ran ' . $this->getName());

        if ($this->throws) {
            throw new RuntimeException('zz broken');
        }

        return $this->exitCode;
    }
}

class ZzUpdateAllWithoutNoerdCommand extends NoerdUpdateAllCommand
{
    protected function isNoerdInstalled(): bool
    {
        return false;
    }
}

beforeEach(function (): void {
    ZzRecordingUpdateCommand::$runs = [];

    // The update commands of the modules the host has installed stay out of the run.
    $installed = array_values(array_filter(
        array_keys(Artisan::all()),
        fn(string $name): bool => str_starts_with($name, 'noerd:update-') && $name !== 'noerd:update-all',
    ));

    $this->register = fn(Command ...$commands) => array_map($this->app[Kernel::class]->registerCommand(...), $commands);
    ($this->register)(
        new ZzRecordingUpdateCommand('noerd:update', ['force', 'build', 'dry-run', 'reset-navigation']),
        new ZzRecordingUpdateCommand('noerd:update-zz-beta'),
        new ZzRecordingUpdateCommand('noerd:update-zz-alpha', ['force', 'reset-navigation']),
        new ZzRecordingUpdateCommand('noerd:schema', []),
    );

    $this->updateAll = fn(array $options = [], array $except = []) => $this->artisan('noerd:update-all', ['--except' => [...$installed, ...$except], ...$options]);
});

it('updates the core, then the modules alphabetically, and writes the schema last', function (): void {
    ($this->updateAll)(['--force' => true])
        ->expectsOutputToContain('ran noerd:update-zz-alpha')
        ->expectsOutputToContain('4 updated, 0 failed')
        ->assertSuccessful();

    expect(array_keys(ZzRecordingUpdateCommand::$runs))->toBe(['noerd:update', 'noerd:update-zz-alpha', 'noerd:update-zz-beta', 'noerd:schema']);
});

it('forwards an option to the commands that take it', function (array $options, array $received): void {
    ($this->updateAll)([...$options, '--no-interaction' => true])->assertSuccessful();

    expect(ZzRecordingUpdateCommand::$runs)->toBe($received);
})->with([
    'none' => [
        [],
        ['noerd:update' => [], 'noerd:update-zz-alpha' => [], 'noerd:update-zz-beta' => [], 'noerd:schema' => []],
    ],
    '--force' => [
        ['--force' => true],
        ['noerd:update' => ['force'], 'noerd:update-zz-alpha' => ['force'], 'noerd:update-zz-beta' => ['force'], 'noerd:schema' => []],
    ],
    '--build' => [
        ['--build' => true],
        ['noerd:update' => ['build'], 'noerd:update-zz-alpha' => [], 'noerd:update-zz-beta' => [], 'noerd:schema' => []],
    ],
    '--reset-navigation' => [
        ['--reset-navigation' => true],
        ['noerd:update' => ['reset-navigation'], 'noerd:update-zz-alpha' => ['reset-navigation'], 'noerd:update-zz-beta' => [], 'noerd:schema' => []],
    ],
]);

it('runs only the dry run of the core update with --dry-run', function (): void {
    ($this->updateAll)(['--dry-run' => true])->assertSuccessful();

    expect(ZzRecordingUpdateCommand::$runs)->toBe(['noerd:update' => ['dry-run']]);
});

it('asks once before it runs without --force', function (string $answer, int $runs): void {
    ($this->updateAll)()
        ->expectsConfirmation('Run these 3 update commands now?', $answer)
        ->assertSuccessful();

    expect(ZzRecordingUpdateCommand::$runs)->toHaveCount($runs);
})->with([
    'accepted' => ['yes', 4],
    'declined' => ['no', 0],
]);

it('runs the remaining commands after one fails, then fails itself', function (int $exitCode, bool $throws, string $reason): void {
    ($this->register)(new ZzRecordingUpdateCommand('noerd:update-zz-alpha', exitCode: $exitCode, throws: $throws));

    ($this->updateAll)(['--force' => true])
        ->expectsOutputToContain($reason)
        ->expectsOutputToContain('Some update commands failed: noerd:update-zz-alpha')
        ->assertFailed();

    expect(ZzRecordingUpdateCommand::$runs)->toHaveKeys(['noerd:update-zz-beta', 'noerd:schema']);
})->with([
    'by its exit code' => [1, false, 'exit code 1'],
    'by an exception' => [0, true, 'zz broken'],
]);

it('skips the commands of --except and names them', function (): void {
    ($this->updateAll)(['--force' => true], except: ['zz-beta', 'noerd:update', 'schema'])
        ->expectsOutputToContain('noerd:update-zz-beta (skipped)')
        ->expectsOutputToContain('noerd:schema (skipped)')
        ->assertSuccessful();

    expect(array_keys(ZzRecordingUpdateCommand::$runs))->toBe(['noerd:update-zz-alpha']);
});

it('updates nothing when --except names no command', function (): void {
    ($this->updateAll)(['--force' => true], except: ['zz-betta'])
        ->expectsOutputToContain('noerd:update-zz-betta')
        ->assertFailed()
        ->run();

    expect(ZzRecordingUpdateCommand::$runs)->toBe([]);
});

it('fails while the base is not installed', function (): void {
    ($this->register)(new ZzUpdateAllWithoutNoerdCommand());

    ($this->updateAll)(['--force' => true])
        ->expectsOutputToContain('Noerd base package has not been installed yet.')
        ->assertFailed();

    expect(ZzRecordingUpdateCommand::$runs)->toBe([]);
});
