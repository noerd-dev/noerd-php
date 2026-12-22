<?php

declare(strict_types=1);

namespace Noerd\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Noerd\Models\NoerdLanguage;
use Noerd\Models\NoerdTenant;
use Noerd\Traits\CreatesInItsTenant;

class NoerdLanguageFactory extends Factory
{
    use CreatesInItsTenant;

    protected $model = NoerdLanguage::class;

    public function definition(): array
    {
        return [
            'tenant_id' => NoerdTenant::factory(),
            'code' => fake()->unique()->languageCode(),
            'name' => fake()->word(),
            'is_active' => true,
            'is_default' => false,
            'sort_order' => 0,
        ];
    }
}
