<?php

declare(strict_types=1);

namespace Noerd\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Noerd\Models\NoerdApp;

/**
 * @extends Factory<NoerdApp>
 */
class NoerdAppFactory extends Factory
{
    protected $model = NoerdApp::class;

    public function definition(): array
    {
        $key = Str::upper(fake()->unique()->lexify('ZZAPP???'));

        return [
            'title' => Str::headline(Str::lower($key)),
            'name' => $key,
            'icon' => 'lucide:layers',
            'route' => Str::lower($key),
            'is_active' => true,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn(array $attributes): array => [
            'is_active' => false,
        ]);
    }
}
