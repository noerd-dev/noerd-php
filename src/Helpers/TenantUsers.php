<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Illuminate\Database\Eloquent\Builder;
use Noerd\Models\NoerdUser;

/**
 * The people of a tenant as options for an assignee field.
 *
 * @internal
 */
final class TenantUsers
{
    public const PICKLIST = 'tenantUsers';

    /**
     * @return list<array{value: int, label: string}>
     */
    public static function options(?string $search = null): array
    {
        $tenantId = TenantHelper::requireTenantId();

        return NoerdUser::query()
            ->whereHas('tenants', fn(Builder $query) => $query->where('noerd_tenants.id', $tenantId))
            ->when($search !== null && $search !== '', fn(Builder $query) => $query->where('name', 'like', '%' . $search . '%'))
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn(NoerdUser $user): array => ['value' => (int) $user->id, 'label' => (string) $user->name])
            ->all();
    }
}
