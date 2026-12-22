<?php

declare(strict_types=1);

namespace Noerd\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Noerd\Enums\Profile;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdApp;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;

/**
 * @extends Factory<NoerdUser>
 */
class NoerdUserFactory extends Factory
{
    protected $model = NoerdUser::class;

    protected static ?string $password;

    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    public function unverified(): static
    {
        return $this->state(fn(array $attributes): array => [
            'email_verified_at' => null,
        ]);
    }

    public function superAdmin(): static
    {
        return $this->afterMaking(static function (NoerdUser $user): void {
            $user->forceFill(['super_admin' => true]);
        });
    }

    /**
     * Attach a fresh tenant and select it; this changes the session for the rest of the test.
     */
    public function withExampleTenant(): static
    {
        return $this->afterCreating(function (NoerdUser $user): void {
            $tenant = NoerdTenant::factory()->create();

            $user->tenants()->attach($tenant->id);
            $user->selected_tenant_id = $tenant->id;
            TenantHelper::setSelectedTenantId($tenant->id);
        });
    }

    /**
     * Like withExampleTenant(), with the ADMIN profile.
     */
    public function adminUser(): static
    {
        return $this->afterCreating(function (NoerdUser $user): void {
            $tenant = NoerdTenant::factory()->create();

            $user->tenants()->attach($tenant->id, ['profile_key' => Profile::Admin->value]);
            $user->selected_tenant_id = $tenant->id;
            TenantHelper::setSelectedTenantId($tenant->id);
        });
    }

    /**
     * Select an app and assign it to the user's tenant; call it after withExampleTenant() or adminUser().
     */
    public function withSelectedApp(string $app): static
    {
        return $this->afterCreating(function (NoerdUser $user) use ($app): void {
            $appName = mb_strtoupper($app);
            TenantHelper::setSelectedApp($appName);

            $tenant = TenantHelper::getSelectedTenant();
            if ($tenant) {
                $tenantApp = NoerdApp::firstOrCreate(
                    ['name' => $appName],
                    [
                        'title' => ucfirst($app),
                        'icon' => mb_strtolower($app) . '::icons.app',
                        'route' => mb_strtolower($app),
                        'is_active' => true,
                    ],
                );
                $tenant->tenantApps()->syncWithoutDetaching([$tenantApp->id]);
            }
        });
    }
}
