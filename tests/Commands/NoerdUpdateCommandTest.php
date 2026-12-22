<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Noerd\Commands\NoerdUpdateCommand;
use Noerd\Services\BoostConfigService;
use Noerd\Tests\TestCase;

uses(TestCase::class);

/** The update without its asset publish, which would write into public/, and without a real boost:update. */
class ZzNoerdUpdateFixtureCommand extends NoerdUpdateCommand
{
    public static int $boostUpdateCalls = 0;

    protected $signature = 'test:noerd-update {--force} {--reset-navigation} {--dry-run} {--build}';

    protected function publishNoerdAssets(): void {}

    protected function boostUpdateAvailable(): bool
    {
        return true;
    }

    protected function boostPackageInstalled(string $name): bool
    {
        return true;
    }

    protected function runBoostUpdate(): void
    {
        static::$boostUpdateCalls++;
    }
}

beforeEach(function (): void {
    $this->app[Kernel::class]->registerCommand(new ZzNoerdUpdateFixtureCommand());
    ZzNoerdUpdateFixtureCommand::$boostUpdateCalls = 0;
    BoostConfigService::markRefreshedInProcess(false);

    $this->packageRoot = dirname(__DIR__, 2);
    $this->originalBasePath = $this->app->basePath();
    $this->hostPath = storage_path('framework/testing/zz-noerd-update');
    File::ensureDirectoryExists($this->hostPath . '/config');
    $this->app->setBasePath($this->hostPath);

    $this->putHostFile = function (string $path, string $content): string {
        File::ensureDirectoryExists(dirname("{$this->hostPath}/{$path}"));
        File::put("{$this->hostPath}/{$path}", $content);

        return "{$this->hostPath}/{$path}";
    };
});

afterEach(function (): void {
    $this->app->setBasePath($this->originalBasePath);
    File::deleteDirectory($this->hostPath);
    BoostConfigService::markRefreshedInProcess(false);
});

it('replaces an edited setup YAML with --force', function (): void {
    $path = 'app-configs/setup/lists/' . File::files($this->packageRoot . '/app-configs/setup/lists')[0]->getFilename();
    $edited = ($this->putHostFile)($path, "title: Edited\n");

    $this->artisan('test:noerd-update', ['--force' => true, '--no-interaction' => true])->assertSuccessful();

    expect(File::get($edited))->toBe(File::get("{$this->packageRoot}/{$path}"));
});

it('publishes the config when the project has none', function (): void {
    $this->artisan('test:noerd-update', ['--no-interaction' => true])->assertSuccessful();

    expect(File::get($this->hostPath . '/config/noerd.php'))->toBe(File::get($this->packageRoot . '/config/noerd.php'));
});

it('keeps an edited navigation, also with --force, and replaces it with --reset-navigation', function (string $area): void {
    $navigation = ($this->putHostFile)("app-configs/{$area}/navigation.yml", "blocks: []\n");

    $this->artisan('test:noerd-update', ['--force' => true, '--no-interaction' => true])->assertSuccessful();
    expect(File::get($navigation))->toBe("blocks: []\n");

    $this->artisan('test:noerd-update', ['--reset-navigation' => true, '--no-interaction' => true, '--force' => true])->assertSuccessful();
    expect(File::get($navigation))->toBe(File::get("{$this->packageRoot}/app-configs/{$area}/navigation.yml"));
})->with(['setup', 'profile']);

it('fails when it cannot create the app configs folder', function (): void {
    ($this->putHostFile)('app-configs', 'a file, no folder');

    // mkdir() also raises a warning, which Laravel would turn into an exception.
    set_error_handler(static fn(): bool => true);

    try {
        $this->artisan('test:noerd-update', ['--no-interaction' => true])
            ->expectsOutputToContain('Failed to create directory')
            ->assertFailed();
    } finally {
        restore_error_handler();
    }

    expect(File::exists($this->hostPath . '/config/noerd.php'))->toBeFalse();
});

it('registers the package and its skills in boost.json and renders the agent files', function (): void {
    ($this->putHostFile)('boost.json', '{"packages": [], "skills": []}');

    $this->artisan('test:noerd-update', ['--no-interaction' => true])
        ->expectsOutputToContain('Boost package registered: noerd/framework')
        ->assertSuccessful();

    $config = File::json($this->hostPath . '/boost.json');
    $shippedSkills = array_map(basename(...), File::directories($this->packageRoot . '/resources/boost/skills'));

    expect($config['packages'])->toBe(['noerd/framework'])
        ->and($config['skills'])->toEqualCanonicalizing($shippedSkills)
        ->and(ZzNoerdUpdateFixtureCommand::$boostUpdateCalls)->toBe(1);
});

it('builds the frontend only with --build', function (array $options, int $builds): void {
    Process::fake();

    $this->artisan('test:noerd-update', ['--no-interaction' => true, ...$options])->assertSuccessful();

    Process::assertRanTimes('npm run build', $builds);
})->with([
    'without' => [[], 0],
    'with' => [['--build' => true], 1],
]);

it('fails when the build fails, after it updated the content', function (): void {
    Process::fake(['npm run build' => Process::result(exitCode: 2)]);

    $this->artisan('test:noerd-update', ['--no-interaction' => true, '--build' => true])
        ->expectsOutputToContain('npm run build finished with errors')
        ->doesntExpectOutputToContain('Noerd content successfully updated!')
        ->assertFailed();

    expect(File::exists($this->hostPath . '/config/noerd.php'))->toBeTrue();
});

it('lists in a dry run what is missing and what differs, and writes nothing', function (): void {
    [$edited, $missing] = array_map(
        fn($file): string => 'app-configs/setup/lists/' . $file->getFilename(),
        array_slice(File::files($this->packageRoot . '/app-configs/setup/lists'), 0, 2),
    );
    ($this->putHostFile)($edited, "title: Edited\n");

    $this->artisan('test:noerd-update', ['--dry-run' => true, '--no-interaction' => true])
        ->expectsOutputToContain('Dry run: nothing is written.')
        ->expectsOutputToContain($missing)
        ->expectsOutputToContain($edited)
        ->assertSuccessful();

    expect(File::get("{$this->hostPath}/{$edited}"))->toBe("title: Edited\n")
        ->and(File::exists("{$this->hostPath}/{$missing}"))->toBeFalse()
        ->and(File::exists($this->hostPath . '/config/noerd.php'))->toBeFalse();
});
