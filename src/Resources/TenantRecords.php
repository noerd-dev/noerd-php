<?php

declare(strict_types=1);

namespace Noerd\Resources;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LogicException;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Traits\BelongsToTenant;

/**
 * The records of a model in the current tenant, through its resource or its `BelongsToTenant`.
 */
final class TenantRecords
{
    public function __construct(private readonly ResourceRegistry $registry) {}

    /**
     * @param  class-string<Model>  $modelClass
     * @return Builder<Model>
     */
    public function query(string $modelClass): Builder
    {
        $tenantId = TenantHelper::requireTenantId();
        $resource = $this->registry->forModel($modelClass);

        if ($resource !== null) {
            $query = $resource->newQuery();

            // A subclass reads through its parent's type but keeps its own relations.
            return $resource->modelClass() === $modelClass ? $query : $query->setModel(new $modelClass());
        }

        if ($this->hasOwnScope($modelClass)) {
            // ofTenant() lifts only the tenant scope; soft deletes and the read guard stay.
            return $modelClass::query()->ofTenant($tenantId);
        }

        throw new LogicException("Register a resource for [{$modelClass}] — it has no tenant of its own.");
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @return Builder<Model>
     */
    public function scopedQuery(string $modelClass): Builder
    {
        if ($this->hasOwnScope($modelClass) || $this->registry->claimsOf($modelClass) === []) {
            return $modelClass::query();
        }

        return $this->query($modelClass);
    }

    /**
     * What a relation field may name: of the accounts the members of the tenant, of the tenants those of the person.
     *
     * @param  class-string<Model>  $modelClass
     * @return Builder<Model>
     */
    public function relatedQuery(string $modelClass): Builder
    {
        if (is_a($modelClass, NoerdUser::class, true)) {
            return $this->tenantMembers($modelClass);
        }

        if (is_a($modelClass, NoerdTenant::class, true)) {
            return $this->reachableTenants($modelClass);
        }

        return $this->scopedQuery($modelClass);
    }

    /**
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $modelClass
     * @return TModel|null
     */
    public function find(string $modelClass, mixed $id): ?Model
    {
        if (! is_int($id) && ! (is_string($id) && ctype_digit($id))) {
            return null;
        }

        return $this->query($modelClass)->find((int) $id);
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @return Builder<Model>
     */
    private function tenantMembers(string $modelClass): Builder
    {
        return $modelClass::query()->whereIn(
            (new $modelClass())->getQualifiedKeyName(),
            DB::table('noerd_tenant_user')->where('tenant_id', TenantHelper::currentTenantId())->select('user_id'),
        );
    }

    /**
     * The tenants the person may work in, every one for a super admin; without a person the current one.
     *
     * @param  class-string<Model>  $modelClass
     * @return Builder<Model>
     */
    private function reachableTenants(string $modelClass): Builder
    {
        $user = NoerdAuth::user();
        $query = $modelClass::query();

        return match (true) {
            $user === null => $query->whereKey(TenantHelper::currentTenantId()),
            AccessHelper::isSuperAdmin($user) => $query,
            default => $query->whereIn($query->getModel()->getQualifiedKeyName(), $user->tenants()->select('noerd_tenants.id')),
        };
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    private function hasOwnScope(string $modelClass): bool
    {
        return in_array(BelongsToTenant::class, class_uses_recursive($modelClass), true);
    }
}
