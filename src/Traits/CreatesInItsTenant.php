<?php

declare(strict_types=1);

namespace Noerd\Traits;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Noerd\Services\TenantContextService;

/**
 * A factory that creates every record inside the context of the tenant it names.
 *
 * @mixin \Illuminate\Database\Eloquent\Factories\Factory<Model>
 */
trait CreatesInItsTenant
{
    protected function store(Collection $results): void
    {
        $results->each(fn(Model $model) => $this->inTenantOf($model, fn() => parent::store($results->filter(fn(Model $other): bool => $other === $model))));
    }

    /**
     * @param  Collection<int, Model>  $instances
     */
    protected function callAfterCreating(Collection $instances, ?Model $parent = null): void
    {
        $instances->each(fn(Model $model) => $this->inTenantOf($model, fn() => parent::callAfterCreating($instances->filter(fn(Model $other): bool => $other === $model), $parent)));
    }

    /**
     * @param  Closure(): mixed  $callback
     */
    private function inTenantOf(Model $model, Closure $callback): mixed
    {
        $tenantId = (int) $model->getAttribute('tenant_id');

        return $tenantId > 0 ? TenantContextService::run($tenantId, $callback) : $callback();
    }
}
