<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Noerd\Models\NoerdTenant;

/**
 * Where a person lands after switching tenants or a dialog without a resource: the start page of their app, else the apps overview.
 *
 * @internal
 */
final class TenantStartPage
{
    public static function url(int $tenantId): string
    {
        $selected = TenantHelper::getSelectedApp();
        $app = $selected === null ? null : NoerdTenant::query()->find($tenantId)?->tenantApps()->namedAny([mb_strtolower($selected)])->first();

        return $app !== null && $app->isInstalled()
            ? route((string) $app->route, absolute: false)
            : route('noerd.apps', absolute: false);
    }
}
