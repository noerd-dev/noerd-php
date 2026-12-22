<?php

declare(strict_types=1);

namespace Noerd\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Noerd\Models\NoerdCollection;
use Noerd\Models\NoerdTenant;
use Noerd\Traits\CreatesInItsTenant;

class NoerdCollectionFactory extends Factory
{
    use CreatesInItsTenant;

    protected $model = NoerdCollection::class;

    public function definition(): array
    {
        return [
            'tenant_id' => NoerdTenant::factory(),
            'collection_key' => fake()->unique()->slug(2),
            'name' => fake()->word(),
        ];
    }
}
