<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Noerd\Helpers\ProvisioningMigration;
use Noerd\Models\NoerdTenant;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenant = NoerdTenant::factory()->create(['name' => 'Zz Acme']);
    $this->appA = ensureTenantApp('ZZ_APP_A');
    $this->appB = ensureTenantApp('ZZ_APP_B');
    $this->path = fn(string $filename): string => database_path("migrations/{$filename}");
    $this->appIds = fn(): array => $this->tenant->fresh()->tenantApps()->pluck('noerd_apps.id')->sort()->values()->all();
});

afterEach(function (): void {
    forgetWrittenProvisioningMigrations();
});

it('sorts after the migration that registers an app and after the ones written before it', function (): void {
    $first = ProvisioningMigration::writeAppAssignments([['action' => 'assign', 'apps' => ['ZZ_APP_A'], 'tenants' => 'all']], 'a test');
    $second = ProvisioningMigration::writeAppAssignments([['action' => 'assign', 'apps' => ['ZZ_APP_B'], 'tenants' => 'all']], 'a test');

    expect(strcmp('9000_01_01_000000_add_zz_tenant_app.php', $first))->toBeLessThan(0)
        ->and(strcmp($first, $second))->toBeLessThan(0);
});

it('assigns on migrate and removes on rollback all but the apps marked to keep', function (): void {
    $filename = ProvisioningMigration::writeAppAssignments([
        ['action' => 'assign', 'apps' => ['ZZ_APP_A'], 'tenants' => ['Zz Acme']],
        ['action' => 'assign', 'apps' => ['ZZ_APP_B'], 'tenants' => ['Zz Acme'], 'hidden' => true, 'keep' => true],
    ], 'a test');

    $this->artisan('migrate', ['--path' => ($this->path)($filename), '--realpath' => true])->assertSuccessful();

    expect(($this->appIds)())->toBe([$this->appA->id, $this->appB->id])
        ->and((bool) $this->tenant->fresh()->tenantApps()->where('noerd_apps.id', $this->appB->id)->sole()->pivot->is_hidden)->toBeTrue();

    $this->artisan('migrate:rollback', ['--path' => ($this->path)($filename), '--realpath' => true])->assertSuccessful();

    expect(($this->appIds)())->toBe([$this->appB->id]);
});

it('runs on a system without the tenant or the app it names', function (): void {
    $filename = ProvisioningMigration::writeAppAssignments([
        ['action' => 'assign', 'apps' => ['ZZ_APP_A', 'ZZ_GONE'], 'tenants' => ['Zz Elsewhere']],
    ], 'a test');

    $this->artisan('migrate', ['--path' => ($this->path)($filename), '--realpath' => true])->assertSuccessful();

    expect(($this->appIds)())->toBe([]);
});

it('writes a tenant name that would close the comment or the string', function (): void {
    $filename = ProvisioningMigration::writeTenantDeletion("Zz */ Corp's", 'a test');
    $content = File::get(($this->path)($filename));

    expect($content)->toContain('Deletes the tenant "Zz * / Corp\'s"')
        ->and($content)->toContain("->delete('Zz */ Corp\\'s')")
        ->and(require ($this->path)($filename))->toBeInstanceOf(Migration::class);
});
