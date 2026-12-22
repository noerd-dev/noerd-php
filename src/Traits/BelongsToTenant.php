<?php

declare(strict_types=1);

namespace Noerd\Traits;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Noerd\Exceptions\MissingTenantContextException;
use Noerd\Exceptions\TenantMismatchException;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdTenant;
use Noerd\Scopes\FixedTenantScope;
use Noerd\Scopes\TenantScope;
use Noerd\Services\TenantContextService;

/**
 * A record of one tenant: written only inside its tenant's context and never moved; saveQuietly() skips the rule.
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope());

        static::creating(function (Model $model): void {
            if (TenantContextService::isSystem()) {
                return;
            }

            $tenantId = TenantHelper::currentTenantId();
            $given = $model->getAttribute('tenant_id');

            if ($tenantId === null) {
                throw MissingTenantContextException::forCreate($model::class, $given);
            }

            if ($given === null || $given === '') {
                $model->setAttribute('tenant_id', $tenantId);

                return;
            }

            if ((int) $given !== $tenantId) {
                throw TenantMismatchException::forCreate($model::class, $tenantId, (int) $given);
            }
        });

        static::updating(function (Model $model): void {
            if ($model->isDirty('tenant_id') && ! TenantContextService::isSystem()) {
                throw TenantMismatchException::forMove($model::class, $model->getOriginal('tenant_id'), $model->getAttribute('tenant_id'));
            }
        });
    }

    /**
     * Lift only the tenant filter for one tenant; soft deletes and the read guard stay.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeOfTenant(Builder $query, int $tenantId): Builder
    {
        return $query->withoutGlobalScope(TenantScope::class)
            ->withGlobalScope(FixedTenantScope::class, new FixedTenantScope($tenantId));
    }

    /**
     * Lift only the tenant filter; soft deletes and the read guard stay.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeAcrossTenants(Builder $query): Builder
    {
        return $query->withoutGlobalScope(TenantScope::class);
    }

    /**
     * @return BelongsTo<NoerdTenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(NoerdTenant::class);
    }
}
