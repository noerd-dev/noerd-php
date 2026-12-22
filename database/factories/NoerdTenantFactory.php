<?php

declare(strict_types=1);

namespace Noerd\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Noerd\Models\NoerdApp;
use Noerd\Models\NoerdTenant;

/**
 * @extends Factory<NoerdTenant>
 */
class NoerdTenantFactory extends Factory
{
    protected $model = NoerdTenant::class;

    public function definition(): array
    {
        return [
            'name' => fake()->company(),
        ];
    }

    public function withApp(string $appName): static
    {
        return $this->afterCreating(function (NoerdTenant $tenant) use ($appName): void {
            $tenantApp = NoerdApp::where('name', $appName)->first();
            if ($tenantApp) {
                $tenant->tenantApps()->attach($tenantApp->id);
            }
        });
    }
}
