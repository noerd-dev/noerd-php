<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Noerd\Http\Frame;
use Noerd\Models\NoerdApp;
use Noerd\Models\NoerdTenant;

/**
 * Decides which app the navigation shows on a page that belongs to another app.
 *
 * @internal
 */
final class SelectedApp
{
    public static function staysOn(Request $request, NoerdTenant $tenant): bool
    {
        $selected = TenantHelper::getSelectedApp();

        return $selected !== null
            && self::usable($tenant, $selected)
            && (Frame::active($request) || ! $request->isMethodSafe() || self::links($request->route()?->getName()));
    }

    /**
     * Select the app the navigation shows on a page of the given apps; a hidden app only as the last resort.
     *
     * @param  list<string>  $apps
     */
    public static function selectFor(Request $request, NoerdTenant $tenant, array $apps): void
    {
        $names = array_values(array_unique(array_map(fn(string $app): string => mb_strtolower(mb_trim($app)), $apps)));
        $rows = $tenant->tenantApps()->namedAny($names)->get();
        $rowNames = $rows->pluck('name')->map(fn(mixed $name): string => mb_strtolower((string) $name))->all();
        $assigned = array_values(array_filter($names, fn(string $name): bool => in_array($name, $rowNames, true) && AccessHelper::canAccessApp($name)));

        if ($assigned === []) {
            return;
        }

        $selected = TenantHelper::getSelectedApp();
        $selectedLower = $selected ? mb_strtolower($selected) : null;

        if ($selectedLower !== null && in_array($selectedLower, $assigned, true)) {
            return;
        }

        if (self::staysOn($request, $tenant)) {
            return;
        }

        $hidden = $rows
            ->filter(fn(NoerdApp $app): bool => (bool) $app->pivot->getAttribute('is_hidden'))
            ->map(fn(NoerdApp $app): string => mb_strtolower($app->name))
            ->values()
            ->all();

        $visible = array_values(array_diff($assigned, $hidden));

        // The page belongs to hidden apps only (a page several apps share):
        // the app whose navigation links it shows its navigation, never the one selected last for another page.
        if ($visible === [] && ($linking = self::linkingApp($request, $tenant)) !== null) {
            TenantHelper::setSelectedApp($linking);

            return;
        }

        // No visible app links it, but the hidden app's own navigation does (its senders, say): that navigation.
        if ($visible === [] && ($own = self::ownLinkingApp($request, $assigned)) !== null) {
            TenantHelper::setSelectedApp($own);

            return;
        }

        if ($visible === [] && $selectedLower !== null && self::usable($tenant, $selectedLower)) {
            return;
        }

        TenantHelper::setSelectedApp(mb_strtoupper($visible[0] ?? $assigned[0]));
    }

    /**
     * Whether the tenant runs the app and the person may access it.
     */
    public static function usable(NoerdTenant $tenant, string $app): bool
    {
        return $tenant->tenantApps()->namedAny([mb_strtolower($app)])->exists() && AccessHelper::canAccessApp($app);
    }

    /**
     * Whether the selected app's navigation — or the given app's — links the page or the list of its record.
     */
    private static function links(?string $routeName, ?string $app = null): bool
    {
        return $routeName !== null
            && (StaticConfigHelper::navigationLinksRoute($routeName, $app)
                || StaticConfigHelper::navigationLinksRoute(Str::beforeLast($routeName, '.') . '.index', $app));
    }

    /**
     * The first of the page's own apps whose navigation links the page; null when none does.
     *
     * @param  list<string>  $apps
     */
    private static function ownLinkingApp(Request $request, array $apps): ?string
    {
        $routeName = $request->route()?->getName();

        foreach ($apps as $app) {
            if (self::links($routeName, $app)) {
                return mb_strtoupper($app);
            }
        }

        return null;
    }

    /**
     * The first visible app of the tenant the person may use whose navigation links the page; null when none does.
     */
    private static function linkingApp(Request $request, NoerdTenant $tenant): ?string
    {
        $routeName = $request->route()?->getName();

        if ($routeName === null) {
            return null;
        }

        foreach ($tenant->tenantApps as $app) {
            /** @var NoerdApp $app */
            $name = (string) $app->name;

            if (! (bool) $app->pivot->getAttribute('is_hidden') && AccessHelper::canAccessApp($name) && self::links($routeName, $name)) {
                return mb_strtoupper($name);
            }
        }

        return null;
    }
}
