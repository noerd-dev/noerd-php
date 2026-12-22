<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Noerd\Enums\Profile;
use Noerd\Helpers\ProvisioningMigration;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $writtenBefore = count(ProvisioningMigration::written());
    $this->writtenMigrations = fn(): array => array_slice(ProvisioningMigration::written(), $writtenBefore);
});

afterEach(function (): void {
    forgetWrittenProvisioningMigrations();
});

it('creates the tenant named by --name', function (): void {
    $this->artisan('noerd:make-tenant', ['--name' => 'Zz Acme'])
        ->expectsOutputToContain("Tenant 'Zz Acme' created")
        ->assertSuccessful();

    expect(NoerdTenant::query()->sole()->name)->toBe('Zz Acme');
});

it('refuses an invalid name with the reason', function (string $name, string $error): void {
    $this->artisan('noerd:make-tenant', ['--name' => $name])
        ->expectsOutput($error)
        ->assertFailed();

    expect(NoerdTenant::query()->exists())->toBeFalse();
})->with([
    'shorter than 3 characters' => ['AB', 'Tenant name must be at least 3 characters.'],
    'longer than 50 characters' => [str_repeat('A', 51), 'Tenant name must be at most 50 characters.'],
]);

it('refuses a second tenant while the environment does not allow one', function (): void {
    config(['noerd.tenants.enabled' => false]);

    $this->artisan('noerd:make-tenant', ['--name' => 'Default'])->assertSuccessful();
    $this->artisan('noerd:make-tenant', ['--name' => 'Zz Second'])
        ->expectsOutputToContain('NOERD_TENANTS=true')
        ->assertFailed();

    expect(NoerdTenant::query()->sole()->name)->toBe('Default');
});

it('makes the named account the administrator and gives the tenant the named apps', function (): void {
    $admin = NoerdUser::factory()->create(['email' => 'ada@example.com']);
    $app = ensureTenantApp('ZZ_CRM');

    $this->artisan('noerd:make-tenant', ['--name' => 'Zz Acme', '--admin' => 'ada@example.com', '--apps' => ['zz_crm']])
        ->assertSuccessful();

    $tenant = NoerdTenant::query()->where('name', 'Zz Acme')->sole();

    expect($tenant->users()->whereKey($admin->id)->first()?->pivot->profile_key)->toBe(Profile::Admin->value)
        ->and($tenant->tenantApps()->pluck('noerd_apps.id')->all())->toBe([$app->id]);
});

it('creates nothing for an account or an app this system does not hold', function (array $options, string $error): void {
    $this->artisan('noerd:make-tenant', ['--name' => 'Zz Acme', ...$options])
        ->expectsOutputToContain($error)
        ->assertFailed();

    expect(NoerdTenant::query()->where('name', 'Zz Acme')->exists())->toBeFalse();
})->with([
    'unknown account' => [['--admin' => 'nobody@example.com'], 'No account signs in as "nobody@example.com"'],
    'unknown app' => [['--apps' => ['ZZ_NOPE']], 'Unknown or inactive app(s): ZZ_NOPE'],
]);

it('writes a migration that creates the tenant once and keeps it on rollback', function (): void {
    $this->artisan('noerd:make-tenant', ['--name' => 'Zz Acme', '--migration' => true])->assertSuccessful();

    $files = ($this->writtenMigrations)();

    expect($files)->toHaveCount(1)
        ->and(NoerdTenant::query()->where('name', 'Zz Acme')->exists())->toBeFalse();

    $this->artisan('migrate', ['--path' => $files[0], '--realpath' => true])->assertSuccessful();
    expect(NoerdTenant::query()->where('name', 'Zz Acme')->count())->toBe(1);

    $this->artisan('migrate:rollback', ['--path' => $files[0], '--realpath' => true])->assertSuccessful();
    expect(NoerdTenant::query()->where('name', 'Zz Acme')->count())->toBe(1);
});

it('asks for the name when no option names it', function (string $name, bool $created): void {
    $command = $this->artisan('noerd:make-tenant')->expectsQuestion('What is the tenant name?', $name);

    $created ? $command->assertSuccessful()->run() : $command->assertFailed()->run();

    expect(NoerdTenant::query()->where('name', $name)->exists())->toBe($created);
})->with([
    'a valid name' => ['Zz Asked', true],
    'a name that is too short' => ['Zz', false],
]);
