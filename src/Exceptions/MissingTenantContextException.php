<?php

declare(strict_types=1);

namespace Noerd\Exceptions;

use RuntimeException;

/**
 * Always thrown: a query without a tenant would see every tenant's rows.
 */
final class MissingTenantContextException extends RuntimeException
{
    public static function forTenant(): self
    {
        return new self('No tenant is known here: no TenantContextService and no signed-in person with a selected tenant. Run the code inside TenantContextService::run().');
    }

    public static function forQuery(string $modelClass): self
    {
        return new self("{$modelClass} was queried without a tenant context. Set one with TenantContextService::run(), query one tenant with ofTenant(), or all of them with acrossTenants() or TenantContextService::system().");
    }

    public static function forCreate(string $modelClass, mixed $tenantId = null): self
    {
        return $tenantId === null || $tenantId === ''
            ? new self("{$modelClass} was created without a tenant context. Create it inside TenantContextService::run().")
            : new self("{$modelClass} of tenant {$tenantId} was created without a tenant context. Naming the tenant_id is not enough: create it inside TenantContextService::run({$tenantId}, …).");
    }
}
