<?php

declare(strict_types=1);

use Illuminate\Database\Seeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Noerd\Database\Seeders\NoerdSettingsSeeder;
use Noerd\Database\Seeders\TenantDemoSeeder;
use Noerd\Models\NoerdApp;
use Noerd\Models\NoerdSettings;
use Noerd\Models\NoerdTenant;
use Noerd\Services\DemoSeederRegistryService;
use Noerd\Services\TenantContextService;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

class ZzDemoSeederA extends Seeder
{
    public function run(): void {}
}

class ZzDemoSeederB extends Seeder
{
    public function run(): void {}
}

class ZzDemoSeederC extends Seeder
{
    public function run(): void {}
}

class ZzAppDemoSeeder extends TenantDemoSeeder
{
    /** @var list<array{int, int|null}> the tenant and the tenant of the context */
    public static array $seeded = [];

    protected ?string $app = 'ZZ_DEMO';

    public function seedTenant(int $tenantId): void
    {
        self::$seeded[] = [$tenantId, TenantContextService::current()];
    }
}

it('runs a module after the modules it requires, in the order the module lists its seeders', function (): void {
    $demoSeederRegistryService = new DemoSeederRegistryService();
    $demoSeederRegistryService->add([ZzDemoSeederC::class], 'zz/books', ['zz/party', 'laravel/framework']);
    $demoSeederRegistryService->add([ZzDemoSeederA::class, ZzDemoSeederB::class], 'zz/party');

    expect($demoSeederRegistryService->all())->toBe([ZzDemoSeederA::class, ZzDemoSeederB::class, ZzDemoSeederC::class]);
});

it('seeds only the tenants holding its app, each in its own tenant context', function (): void {
    ZzAppDemoSeeder::$seeded = [];
    $app = NoerdApp::factory()->create(['name' => 'ZZ_DEMO', 'is_active' => true]);
    $holding = NoerdTenant::factory()->create();
    NoerdTenant::factory()->create();
    $holding->assignApp($app);

    (new ZzAppDemoSeeder())->run();

    expect(ZzAppDemoSeeder::$seeded)->toBe([[$holding->id, $holding->id]]);
});

it('registers the seeder of the settings, which gives every tenant its own', function (): void {
    $tenants = NoerdTenant::factory()->count(2)->create();

    (new NoerdSettingsSeeder())->run();

    expect(app(DemoSeederRegistryService::class)->all())->toContain(NoerdSettingsSeeder::class)
        ->and($tenants->every(fn(NoerdTenant $tenant): bool => NoerdSettings::forTenant($tenant->id)->exists))->toBeTrue();
});
