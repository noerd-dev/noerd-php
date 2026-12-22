<?php

declare(strict_types=1);

namespace Noerd\Services;

use Noerd\Contracts\DynamicNavigationProviderContract;

/**
 * The sources of generated navigation blocks.
 *
 * @internal
 */
final class DynamicNavigationRegistryService
{
    /** @var array<string, DynamicNavigationProviderContract> */
    private array $providers = [];

    public function register(DynamicNavigationProviderContract $provider): void
    {
        $this->providers[$provider->type()] = $provider;
    }

    public function get(string $type): ?DynamicNavigationProviderContract
    {
        return $this->providers[$type] ?? null;
    }
}
