<?php

declare(strict_types=1);

namespace Noerd\Resources\Core;

use Illuminate\Database\Eloquent\Builder;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\NoerdAuth;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Resources\ModelResource;
use Noerd\Resources\Operation;
use Noerd\Resources\ResourceContext;

/**
 * The tenants a person administers: read and renamed, never created or deleted here.
 */
class NoerdTenantResource extends ModelResource
{
    protected string|false|null $listYaml = 'noerd::tenants-list';

    protected string|false|null $detailYaml = 'noerd::tenant-detail';
    public static function model(): string
    {
        return NoerdTenant::class;
    }

    public static function contract(): array
    {
        return [
            'label' => 'tenant',
            'operations' => ['list', 'get', 'update'],
            'tenantColumn' => null,
            'fields' => [
                'name' => ['type' => 'string', 'required' => true, 'sortable' => true, 'min' => 3, 'max' => 255],
            ],
        ];
    }

    public static function ownsModel(): bool
    {
        return false;
    }

    /**
     * Every tenant for a super admin, else the tenants the person administers, whatever tenant they work in.
     *
     * @return Builder<NoerdTenant>
     */
    public function newQuery(): Builder
    {
        $query = NoerdTenant::query();
        $user = NoerdAuth::user();

        if (! $user instanceof NoerdUser) {
            return $query->whereRaw('1 = 0');
        }

        if (! AccessHelper::isSuperAdmin($user)) {
            $query->whereIn($query->qualifyColumn('id'), $user->adminTenants()->pluck('noerd_tenants.id'));
        }

        return $query;
    }

    /**
     * Only for a tenant administrator: a tenant is the tenant itself, no object of its permissions.
     */
    protected function objectPermitted(Operation $operation, ResourceContext $context): bool
    {
        return AccessHelper::administersAnyTenant($context->user);
    }
}
