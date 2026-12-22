<?php

declare(strict_types=1);

namespace Noerd\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Noerd\Exceptions\MissingTenantContextException;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\TenantHelper;
use Noerd\Services\TenantContextService;

/**
 * @implements Scope<Model>
 */
class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        if (TenantContextService::isSystem()) {
            return;
        }

        // The same resolver the creating hook stamps from, so scoping and stamping never diverge.
        $tenantId = TenantHelper::currentTenantId();

        if ($tenantId) {
            $builder->where($model->getTable() . '.tenant_id', $tenantId);

            return;
        }

        // A tenant-less account yields no rows rather than every tenant's.
        if (NoerdAuth::check()) {
            $builder->whereRaw('1 = 0');

            return;
        }

        // Without user and context a query would see every tenant's rows.
        throw MissingTenantContextException::forQuery($model::class);
    }
}
