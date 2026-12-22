<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Noerd\Helpers\ProvisioningMigration;
use Noerd\Models\NoerdTenant;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenant = NoerdTenant::factory()->create(['name' => 'Zz Acme']);
    $writtenBefore = count(ProvisioningMigration::written());
    $this->writtenMigrations = fn(): array => array_slice(ProvisioningMigration::written(), $writtenBefore);
});

afterEach(function (): void {
    forgetWrittenProvisioningMigrations();
});

it('deletes the tenant named by its name after asking', function (): void {
    $this->artisan('noerd:delete-tenant', ['--tenant' => 'Zz Acme'])
        ->expectsConfirmation('Delete the tenant Zz Acme?', 'yes')
        ->expectsOutput("Tenant 'Zz Acme' deleted.")
        ->assertSuccessful();

    expect(NoerdTenant::query()->whereKey($this->tenant->id)->exists())->toBeFalse();
});

it('deletes nothing when the question is declined', function (): void {
    $this->artisan('noerd:delete-tenant', ['--tenant' => (string) $this->tenant->id])
        ->expectsConfirmation('Delete the tenant Zz Acme?', 'no')
        ->expectsOutput('Nothing was deleted.')
        ->assertSuccessful();

    expect(NoerdTenant::query()->whereKey($this->tenant->id)->exists())->toBeTrue();
});

it('needs --force in a non-interactive run', function (): void {
    $this->artisan('noerd:delete-tenant', ['--tenant' => 'Zz Acme', '--no-interaction' => true])
        ->expectsOutputToContain('pass --force')
        ->assertFailed();

    expect(NoerdTenant::query()->whereKey($this->tenant->id)->exists())->toBeTrue();

    $this->artisan('noerd:delete-tenant', ['--tenant' => 'Zz Acme', '--force' => true, '--no-interaction' => true])
        ->assertSuccessful();

    expect(NoerdTenant::query()->whereKey($this->tenant->id)->exists())->toBeFalse();
});

it('refuses a tenant this system does not hold', function (): void {
    $this->artisan('noerd:delete-tenant', ['--tenant' => 'Nobody', '--force' => true])
        ->expectsOutput('No tenant named "Nobody" on this system — skipped.')
        ->assertFailed();
});

it('writes a migration that deletes the tenant by its name', function (): void {
    $this->artisan('noerd:delete-tenant', ['--tenant' => (string) $this->tenant->id, '--migration' => true])->assertSuccessful();

    $files = ($this->writtenMigrations)();

    expect($files)->toHaveCount(1)
        ->and(File::get($files[0]))->toContain("->delete('Zz Acme')")
        ->and(NoerdTenant::query()->whereKey($this->tenant->id)->exists())->toBeTrue();

    $this->artisan('migrate', ['--path' => $files[0], '--realpath' => true])->assertSuccessful();

    expect(NoerdTenant::query()->whereKey($this->tenant->id)->exists())->toBeFalse();
});

it('asks which tenant to delete', function (): void {
    $this->artisan('noerd:delete-tenant', ['--force' => true])
        ->expectsQuestion('Which tenant should be deleted?', (string) $this->tenant->id)
        ->assertSuccessful()
        ->run();

    expect(NoerdTenant::query()->exists())->toBeFalse();
});

it('finds the tenant to delete by a search while there are more than ten', function (): void {
    NoerdTenant::factory()->count(10)->sequence(fn($sequence): array => ['name' => "Zz Filler {$sequence->index}"])->create();

    $this->artisan('noerd:delete-tenant', ['--force' => true])
        ->expectsQuestion('Which tenant should be deleted?', 'acm')
        ->expectsQuestion('Which tenant should be deleted?', (string) $this->tenant->id)
        ->assertSuccessful()
        ->run();

    expect(NoerdTenant::query()->whereKey($this->tenant->id)->exists())->toBeFalse()
        ->and(NoerdTenant::query()->count())->toBe(10);
});

it('needs --tenant in a non-interactive run', function (): void {
    $this->artisan('noerd:delete-tenant', ['--no-interaction' => true])
        ->expectsOutputToContain('pass --tenant')
        ->assertFailed();
});

it('fails while there is no tenant', function (): void {
    $this->tenant->delete();

    $this->artisan('noerd:delete-tenant')
        ->expectsOutput('No tenants found.')
        ->assertFailed();
});
