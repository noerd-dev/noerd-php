<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Services\RequestStateService;
use Noerd\Shell\ShellRegistry;

/**
 * Tenants work in the background always; `noerd.tenants.enabled` shows them in the screens and allows further ones.
 */
final class Tenancy
{
    /**
     * Whether tenants are switched on: shown in the screens, and a further one may be created.
     */
    public static function enabled(): bool
    {
        return (bool) config('noerd.tenants.enabled');
    }

    /**
     * Whether the screens speak of tenants; switching them off never hides tenants that exist already.
     */
    public static function multiple(): bool
    {
        return self::enabled() || self::holdsSeveralTenants();
    }

    /**
     * Whether an admin may create a further tenant on a screen.
     */
    public static function mayCreateTenant(?NoerdUser $user): bool
    {
        return self::enabled()
            && $user !== null
            && AccessHelper::isAdmin($user);
    }

    public static function showsSwitcher(NoerdUser $user): bool
    {
        return self::multiple()
            && ($user->accessibleTenants()->count() > 1
                || (self::mayCreateTenant($user) && app(ShellRegistry::class)->hasTenantCreation()));
    }

    /**
     * Whether the database holds more than one tenant; asked once per request.
     */
    private static function holdsSeveralTenants(): bool
    {
        $state = &RequestStateService::bucket('noerd.tenancy');

        return $state['several'] ??= NoerdTenant::query()->count() > 1;
    }
}
