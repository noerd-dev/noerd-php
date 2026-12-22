<?php

declare(strict_types=1);

namespace Noerd\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * A global scope instead of a plain where, so Eloquent groups an `orWhere()` of the caller.
 *
 * @implements Scope<Model>
 */
final readonly class FixedTenantScope implements Scope
{
    public function __construct(private int $tenantId) {}

    public function apply(Builder $builder, Model $model): void
    {
        $builder->where($model->qualifyColumn('tenant_id'), $this->tenantId);
    }
}
