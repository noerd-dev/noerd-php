<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Illuminate\Support\Facades\Route;
use Noerd\Models\NoerdApp;

/**
 * Where a person lands after sign-in: the home, or the only app they can open; an administrator always lands home.
 *
 * @internal
 */
class LandingPage
{
    public static function path(): string
    {
        $home = route('noerd.apps', absolute: false);
        $user = NoerdAuth::user();

        if ($user === null || AccessHelper::isAdmin($user)) {
            return $home;
        }

        $apps = (TenantHelper::getSelectedTenant()->tenantApps ?? collect())
            ->filter(fn(NoerdApp $app): bool => ! $app->pivot->getAttribute('is_hidden')
                && (bool) $app->is_active
                && AccessHelper::canAccessApp($app->name)
                && Route::has((string) $app->route))
            ->values();

        if ($apps->count() !== 1) {
            return $home;
        }

        TenantHelper::setSelectedApp($apps->first()->name);

        return route((string) $apps->first()->route, absolute: false);
    }
}
