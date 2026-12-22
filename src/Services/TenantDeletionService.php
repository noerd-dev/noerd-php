<?php

declare(strict_types=1);

namespace Noerd\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Noerd\Events\TenantDeleting;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Models\NoerdUserSetting;

/**
 * Deletes a tenant with everything that belongs to it; the caller checks who may start it.
 */
final class TenantDeletionService
{
    private const DELETING = 'noerd.deleting-tenants';

    /**
     * While a tenant is being deleted, none of its records may refuse its delete.
     */
    public static function isDeleting(int $tenantId): bool
    {
        return isset(RequestStateService::bucket(self::DELETING)[$tenantId]);
    }

    public function delete(NoerdTenant $tenant): void
    {
        $tenantId = (int) $tenant->getKey();

        DB::transaction(function () use ($tenant, $tenantId): void {
            $members = NoerdUser::query()
                ->whereHas('tenants', fn(Builder $query): Builder => $query->whereKey($tenantId))
                ->get();

            foreach ($members as $member) {
                $tenant->removeMember($member);
            }

            foreach (NoerdUserSetting::query()->with('user')->where('selected_tenant_id', $tenantId)->get() as $setting) {
                $setting->update(['selected_tenant_id' => $setting->user?->firstTenantIdExcept($tenantId)]);
            }

            $deleting = &RequestStateService::bucket(self::DELETING);
            $deleting[$tenantId] = true;

            try {
                TenantContextService::run($tenantId, fn() => TenantDeleting::dispatch($tenant));

                $tenant->delete();
            } finally {
                unset($deleting[$tenantId]);
            }
        });
    }
}
