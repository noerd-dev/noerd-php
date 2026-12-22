<?php

declare(strict_types=1);

namespace Noerd\Traits;

use Noerd\Helpers\TenantHelper;
use Noerd\Scopes\TenantScope;
use Noerd\Services\RequestStateService;
use Noerd\Services\TenantContextService;
use RuntimeException;

/**
 * One row per tenant; `forTenant()` answers the row or an unsaved instance with `tenantDefaults()`.
 */
trait TenantSingleton
{
    public static function bootTenantSingleton(): void
    {
        static::saved(static function (): void {
            static::forgetTenantSingletons();
        });
        static::deleted(static function (): void {
            static::forgetTenantSingletons();
        });
    }

    /**
     * The attribute values a tenant without a row behaves with.
     *
     * @return array<string, mixed>
     */
    public static function tenantDefaults(): array
    {
        return [];
    }

    public static function forTenant(?int $tenantId = null): static
    {
        $tenantId ??= TenantHelper::currentTenantId();

        if ($tenantId === null) {
            throw new RuntimeException(sprintf(
                '%s::forTenant() needs a tenant: none is selected and none was passed.',
                static::class,
            ));
        }

        $memo = &RequestStateService::bucket(self::tenantSingletonBucket());

        if (isset($memo[$tenantId])) {
            return $memo[$tenantId];
        }

        // Only the tenant filter is lifted; every other global scope stays.
        $query = static::query()->withoutGlobalScope(TenantScope::class);
        $row = $query->where($query->qualifyColumn('tenant_id'), $tenantId)->first();

        $row ??= static::query()->newModelInstance()->forceFill(['tenant_id' => $tenantId] + static::tenantDefaults());

        return $memo[$tenantId] = $row;
    }

    public static function existsForTenant(?int $tenantId = null): bool
    {
        return static::forTenant($tenantId)->exists;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public static function updateForTenant(array $attributes, ?int $tenantId = null): static
    {
        $row = static::forTenant($tenantId);
        $row->fill($attributes);

        // The write runs in the named tenant, so an operator may update another tenant's row.
        TenantContextService::run((int) $row->getAttribute('tenant_id'), fn(): bool => $row->save());

        return $row;
    }

    public static function forgetTenantSingletons(): void
    {
        RequestStateService::forget(self::tenantSingletonBucket());
    }

    private static function tenantSingletonBucket(): string
    {
        return 'noerd.tenant-singleton.' . static::class;
    }
}
