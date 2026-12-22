<?php

declare(strict_types=1);

namespace Noerd\Contracts;

/**
 * A model with one row per tenant, implemented by the TenantSingleton trait.
 */
interface TenantSingletonContract
{
    /**
     * The values a tenant without a row behaves with.
     *
     * @return array<string, mixed>
     */
    public static function tenantDefaults(): array;

    /**
     * The tenant's row, or an unsaved instance carrying the defaults.
     */
    public static function forTenant(?int $tenantId = null): static;

    public static function existsForTenant(?int $tenantId = null): bool;

    /**
     * @param  array<string, mixed>  $attributes
     */
    public static function updateForTenant(array $attributes, ?int $tenantId = null): static;

    public static function forgetTenantSingletons(): void;
}
