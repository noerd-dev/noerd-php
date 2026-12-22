<?php

declare(strict_types=1);

namespace Noerd\Database\Seeders;

use Faker\Generator;
use Illuminate\Database\Seeder;
use Noerd\Models\NoerdTenant;
use Noerd\Services\TenantContextService;

/**
 * The base of a demo seeder: fills every tenant holding `$app`, each inside its own tenant context.
 */
abstract class TenantDemoSeeder extends Seeder
{
    /** Null seeds every tenant. */
    protected ?string $app = null;

    private ?Generator $faker = null;

    /**
     * Runs inside the tenant's context.
     */
    abstract public function seedTenant(int $tenantId): void;

    public function run(): void
    {
        $tenants = NoerdTenant::query()->orderBy('id');

        if ($this->app !== null) {
            $tenants->whereHas('tenantApps', fn($query) => $query->whereRaw('UPPER(name) = ?', [mb_strtoupper($this->app)]));
        }

        $tenants->each(fn(NoerdTenant $tenant) => TenantContextService::run((int) $tenant->id, fn() => $this->seedTenant((int) $tenant->id)));
    }

    protected function faker(): Generator
    {
        return $this->faker ??= fake('de_DE');
    }

    /**
     * The ids of the tenant's members, oldest first.
     *
     * @return list<int>
     */
    protected function membersOf(int $tenantId): array
    {
        return NoerdTenant::query()->findOrFail($tenantId)->users()->orderBy('noerd_users.id')->pluck('noerd_users.id')->map(fn($id): int => (int) $id)->all();
    }
}
