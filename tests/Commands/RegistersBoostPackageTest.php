<?php

declare(strict_types=1);

use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\File;
use Noerd\Commands\Concerns\RegistersBoostPackage;
use Noerd\Services\BoostConfigService;
use Noerd\Tests\TestCase;

uses(TestCase::class);

class ZzBoostRegistrationFixtureCommand extends Command
{
    use RegistersBoostPackage;

    public static bool $updateAvailable = true;

    public static int $updateCalls = 0;

    protected $signature = 'test:register-boost {root}';

    public function handle(): int
    {
        $this->registerBoostPackage((string) $this->argument('root'));

        return self::SUCCESS;
    }

    protected function boostUpdateAvailable(): bool
    {
        return static::$updateAvailable;
    }

    protected function runBoostUpdate(): void
    {
        static::$updateCalls++;
    }
}

beforeEach(function (): void {
    ZzBoostRegistrationFixtureCommand::$updateAvailable = true;
    ZzBoostRegistrationFixtureCommand::$updateCalls = 0;
    BoostConfigService::markRefreshedInProcess(false);

    $this->app[Kernel::class]->registerCommand(new ZzBoostRegistrationFixtureCommand());

    $this->originalBasePath = $this->app->basePath();
    $this->hostPath = storage_path('framework/testing/zz-boost-registration');
    File::ensureDirectoryExists($this->hostPath);
    $this->app->setBasePath($this->hostPath);

    $this->packageRoot = $this->hostPath . '/packages/boost-fixture';
    File::ensureDirectoryExists($this->packageRoot . '/resources/boost/guidelines');
    File::ensureDirectoryExists($this->packageRoot . '/resources/boost/skills/zz-skill');
    File::put($this->packageRoot . '/composer.json', json_encode(['name' => 'zz/boost-fixture']));
    File::put($this->packageRoot . '/resources/boost/guidelines/core.blade.php', "## Zz\n");
    File::put($this->packageRoot . '/resources/boost/skills/zz-skill/SKILL.md', "---\nname: zz-skill\ndescription: Fixture skill\n---\n# Zz\n");
    File::ensureDirectoryExists($this->hostPath . '/vendor/zz/boost-fixture');

    $this->boostJson = $this->hostPath . '/boost.json';
    File::put($this->boostJson, json_encode(['agents' => ['claude_code'], 'packages' => ['zz/other'], 'skills' => []]));
});

afterEach(function (): void {
    $this->app->setBasePath($this->originalBasePath);
    File::deleteDirectory($this->hostPath);
    BoostConfigService::markRefreshedInProcess(false);
});

it('registers the package and its skills and refreshes the agent files', function (): void {
    $this->artisan('test:register-boost', ['root' => $this->packageRoot])
        ->expectsOutputToContain('Boost package registered: zz/boost-fixture')
        ->expectsOutputToContain('Boost skills registered: zz-skill')
        ->assertSuccessful();

    $config = File::json($this->boostJson);

    expect($config['packages'])->toBe(['zz/other', 'zz/boost-fixture'])
        ->and($config['skills'])->toBe(['zz-skill'])
        ->and(ZzBoostRegistrationFixtureCommand::$updateCalls)->toBe(1);
});

it('refreshes the agent files once per process and for every added package', function (): void {
    $this->artisan('test:register-boost', ['root' => $this->packageRoot])->assertSuccessful();
    $this->artisan('test:register-boost', ['root' => $this->packageRoot])
        ->expectsOutputToContain('Boost package already registered: zz/boost-fixture')
        ->assertSuccessful();

    expect(ZzBoostRegistrationFixtureCommand::$updateCalls)->toBe(1);

    File::put($this->packageRoot . '/composer.json', json_encode(['name' => 'zz/second']));
    File::ensureDirectoryExists($this->hostPath . '/vendor/zz/second');
    $this->artisan('test:register-boost', ['root' => $this->packageRoot])->assertSuccessful();

    expect(ZzBoostRegistrationFixtureCommand::$updateCalls)->toBe(2);
});

it('names the package to add when Boost is not set up', function (): void {
    File::delete($this->boostJson);

    $this->artisan('test:register-boost', ['root' => $this->packageRoot])
        ->expectsOutputToContain('Laravel Boost is not set up (no boost.json): add "zz/boost-fixture"')
        ->assertSuccessful();

    expect(File::exists($this->boostJson))->toBeFalse()
        ->and(ZzBoostRegistrationFixtureCommand::$updateCalls)->toBe(0);
});

it('ignores a package Boost has nothing to render for', function (Closure $change): void {
    $change($this->packageRoot);
    $before = File::get($this->boostJson);

    $this->artisan('test:register-boost', ['root' => $this->packageRoot])
        ->doesntExpectOutputToContain('Boost')
        ->assertSuccessful();

    expect(File::get($this->boostJson))->toBe($before)
        ->and(ZzBoostRegistrationFixtureCommand::$updateCalls)->toBe(0);
})->with([
    'without guideline and skills' => [fn(string $packageRoot) => File::deleteDirectory($packageRoot . '/resources/boost')],
    'without a composer name' => [fn(string $packageRoot) => File::put($packageRoot . '/composer.json', '{"description": "nameless"}')],
]);

it('registers only skills with a name in their front matter', function (): void {
    File::ensureDirectoryExists($this->packageRoot . '/resources/boost/skills/zz-nameless');
    File::put($this->packageRoot . '/resources/boost/skills/zz-nameless/SKILL.md', "# No front matter\n");

    $this->artisan('test:register-boost', ['root' => $this->packageRoot])->assertSuccessful();

    expect(File::json($this->boostJson)['skills'])->toBe(['zz-skill']);
});

it('refuses a package that is not installed through Composer', function (): void {
    File::deleteDirectory($this->hostPath . '/vendor/zz/boost-fixture');
    $before = File::get($this->boostJson);

    $this->artisan('test:register-boost', ['root' => $this->packageRoot])
        ->expectsOutputToContain('zz/boost-fixture is not installed via Composer')
        ->assertSuccessful();

    expect(File::get($this->boostJson))->toBe($before)
        ->and(ZzBoostRegistrationFixtureCommand::$updateCalls)->toBe(0);
});

it('leaves an invalid boost.json untouched', function (): void {
    File::put($this->boostJson, "{ broken\n");

    $this->artisan('test:register-boost', ['root' => $this->packageRoot])
        ->expectsOutputToContain('boost.json is not valid JSON')
        ->assertSuccessful();

    expect(File::get($this->boostJson))->toBe("{ broken\n");
});

it('points to boost:update when the command is not available', function (): void {
    ZzBoostRegistrationFixtureCommand::$updateAvailable = false;

    $this->artisan('test:register-boost', ['root' => $this->packageRoot])
        ->expectsOutputToContain('Run php artisan boost:update')
        ->assertSuccessful();

    expect(File::json($this->boostJson)['packages'])->toContain('zz/boost-fixture')
        ->and(ZzBoostRegistrationFixtureCommand::$updateCalls)->toBe(0);
});
