<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Noerd\Models\NoerdApp;
use Noerd\Models\NoerdTenant;
use Noerd\Tests\Support\UsesThrowawayProject;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, UsesThrowawayProject::class);

beforeEach(function (): void {
    $this->startThrowawayProject();
    config(['noerd.generators.search_modules' => false]);

    $this->describeApp = fn(array $options = []) => $this->artisan('noerd:make-app', $options)
        ->expectsQuestion('App Title (display name, e.g. Inventory Management)', 'Zz Stock')
        ->expectsQuestion('App Name (unique identifier, e.g. INVENTORY)', 'zz stock')
        ->expectsQuestion('Search for a Lucide icon', 'calculator')
        ->expectsQuestion('Search for a Lucide icon', 'lucide:calculator');
});

it('asks for title, name and icon and leaves the tenants for later', function (): void {
    NoerdTenant::factory()->create();

    ($this->describeApp)()
        ->expectsConfirmation('The app is registered by a migration. Also write one that assigns it to tenants?', 'no')
        ->expectsOutputToContain('noerd:assign-apps-to-tenant --apps=ZZ-STOCK')
        ->assertSuccessful()
        ->run();

    $app = NoerdApp::query()->where('name', 'ZZ-STOCK')->sole();

    expect($app->only(['title', 'icon', 'route']))->toBe(['title' => 'Zz Stock', 'icon' => 'lucide:calculator', 'route' => 'zz-stock'])
        ->and($app->tenants()->count())->toBe(0);
});

it('assigns the new app to the tenants the person picks, by a migration', function (string $scope, array $picked, array $expected): void {
    $first = NoerdTenant::factory()->create(['name' => 'Zz First']);
    NoerdTenant::factory()->create(['name' => 'Zz Second']);

    $command = ($this->describeApp)()
        ->expectsConfirmation('The app is registered by a migration. Also write one that assigns it to tenants?', 'yes')
        ->expectsQuestion("Which tenants should get 'ZZ-STOCK'?", $scope);

    if ($scope === 'some') {
        $command->expectsQuestion("Which tenants should 'ZZ-STOCK' be assigned to?", $picked === [] ? [] : [$first->id]);
    }

    $command->assertSuccessful()->run();

    expect(NoerdApp::query()->where('name', 'ZZ-STOCK')->sole()->tenants()->orderBy('name')->pluck('noerd_tenants.name')->all())->toBe($expected);
})->with([
    'every tenant' => ['all', [], ['Zz First', 'Zz Second']],
    'one tenant' => ['some', ['first'], ['Zz First']],
    'no tenant' => ['some', [], []],
]);

describe('as a module', function (): void {
    beforeEach(function (): void {
        config(['noerd.generators.search_modules' => true]);
        $this->commands = [];
        $this->failing = null;
        Process::fake(function (PendingProcess $process) {
            $this->commands[] = $line = implode(' ', (array) $process->command);

            return $this->failing !== null && str_contains($line, $this->failing)
                ? Process::result(errorOutput: 'Zz broken', exitCode: 1)
                : Process::result();
        });
        $this->describeModule = fn() => $this->artisan('noerd:make-app')
            ->expectsQuestion('Where should the app be created?', 'module')
            ->expectsQuestion('App Title (display name, e.g. Inventory Management)', 'Zz Stock')
            ->expectsQuestion('App Name (unique identifier, e.g. INVENTORY)', 'ZZ-STOCK')
            ->expectsQuestion('Search for a Lucide icon', '')
            ->expectsQuestion('Search for a Lucide icon', 'lucide:calculator')
            ->expectsQuestion('Vendor (starts the package name and the namespace)', 'Acme');
    });

    it('scaffolds the module, tells Composer and runs its install command', function (): void {
        ($this->describeModule)()->assertSuccessful()->run();

        expect($this->projectPath . '/app-modules/zz-stock/composer.json')->toBeFile()
            ->and(collect($this->commands)->contains(fn(string $command): bool => str_starts_with($command, 'composer update acme/zz-stock')))->toBeTrue()
            ->and(collect($this->commands)->last())->toContain('artisan noerd:install-zz-stock --scaffold');
    });

    it('names the command to run by hand when Composer or the installation fails', function (string $failing, bool $installs): void {
        $this->failing = $failing;

        ($this->describeModule)()
            ->expectsOutputToContain('php artisan noerd:install-zz-stock')
            ->assertFailed()
            ->run();

        expect(collect($this->commands)->contains(fn(string $command): bool => str_contains($command, 'noerd:install-zz-stock')))->toBe($installs);
    })->with([
        'composer' => ['composer update', false],
        'install' => ['noerd:install-zz-stock', true],
    ]);

    it('only scaffolds for a scripted call', function (): void {
        $this->artisan('noerd:make-app', ['--module' => true, '--title' => 'Zz Stock', '--name' => 'ZZ-STOCK', '--icon' => 'calculator', '--vendor' => 'acme'])
            ->assertSuccessful()
            ->run();

        expect(File::json($this->projectPath . '/app-modules/zz-stock/composer.json')['name'])->toBe('acme/zz-stock')
            ->and(collect($this->commands)->contains(fn(string $command): bool => str_contains($command, 'noerd:install-zz-stock')))->toBeFalse();
    });

    it('refuses a route of its own, and a module folder or an app that exists', function (): void {
        $options = ['--module' => true, '--title' => 'Zz Stock', '--name' => 'ZZ-STOCK', '--icon' => 'calculator'];

        $this->artisan('noerd:make-app', [...$options, '--route' => 'zz.index'])->expectsOutputToContain('--route option cannot be combined')->assertFailed()->run();

        NoerdApp::factory()->create(['name' => 'ZZ-STOCK']);
        $this->artisan('noerd:make-app', $options)->expectsOutput("App with name 'ZZ-STOCK' already exists.")->assertFailed()->run();

        File::ensureDirectoryExists($this->projectPath . '/app-modules/zz-stock');
        $this->artisan('noerd:make-app', $options)->expectsOutput('Module directory already exists: app-modules/zz-stock')->assertFailed()->run();

        expect(File::allFiles($this->projectPath . '/app-modules/zz-stock'))->toBe([]);
    });
});
