<?php

declare(strict_types=1);

namespace Noerd\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Noerd\Helpers\CurrencyHelper;
use Noerd\Helpers\Locales;
use Noerd\Models\NoerdSettings;
use Noerd\Models\NoerdTenant;
use Noerd\Traits\CreatesInItsTenant;

/**
 * @extends Factory<NoerdSettings>
 */
class NoerdSettingsFactory extends Factory
{
    use CreatesInItsTenant;

    protected $model = NoerdSettings::class;

    public function definition(): array
    {
        // Deterministic: formatting tests rely on these values.
        return [
            'tenant_id' => NoerdTenant::factory(),
            'currency' => CurrencyHelper::DEFAULT_CURRENCY,
            'locale' => Locales::DEFAULT,
        ];
    }

    public function withCurrency(string $currency): static
    {
        return $this->state(fn(array $attributes): array => [
            'currency' => $currency,
        ]);
    }

    public function withLocale(string $locale): static
    {
        return $this->state(fn(array $attributes): array => [
            'locale' => $locale,
        ]);
    }

    public function withDefaultLanguage(string $languageCode): static
    {
        return $this->state(fn(array $attributes): array => [
            'default_language' => $languageCode,
        ]);
    }
}
