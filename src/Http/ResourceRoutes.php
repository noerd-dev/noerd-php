<?php

declare(strict_types=1);

namespace Noerd\Http;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Noerd\Data\Screen;
use Noerd\Http\Controllers\ResourceController;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceRegistry;
use Noerd\Services\ScreenAccessService;

/**
 * Which resource a route belongs to, and whether a screen shows its page.
 *
 * @internal
 */
final class ResourceRoutes
{
    private const LIST_PAGES = ['index', 'bulk', 'reorder'];

    private const DETAIL_PAGES = ['create', 'store', 'show', 'edit', 'update', 'destroy', 'changed'];

    private const PAGES = ['index', 'show', 'create', 'edit', 'destroy'];

    /**
     * The key of the resource whose list or form the route serves, or null.
     */
    public static function resourceKeyOf(Route $route): ?string
    {
        $screen = Screen::fromRoute($route);
        $resource = $screen?->ofResource() === true ? $screen->resource : null;

        if (! is_string($resource) || $resource === '') {
            return null;
        }

        try {
            return app(ResourceRegistry::class)->keyOf($resource);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * The name base of the routes of a resource; `$preferred` wins while it belongs to it, else the base with the most pages.
     */
    public static function baseOf(string $key, ?string $preferred = null): ?string
    {
        $routes = Router::getRoutes();
        $candidate = $preferred === null ? null : $routes->getByName("{$preferred}.action");

        if ($candidate !== null && self::resourceKeyOf($candidate) === $key) {
            return $preferred;
        }

        $best = null;
        $pages = -1;

        foreach ($routes->getRoutesByName() as $name => $route) {
            if (! str_ends_with($name, '.action') || self::resourceKeyOf($route) !== $key) {
                continue;
            }

            $base = Str::beforeLast($name, '.');
            $count = count(array_filter(self::PAGES, fn(string $page): bool => $routes->hasNamedRoute("{$base}.{$page}")));

            if ($count > $pages) {
                [$best, $pages] = [$base, $count];
            }
        }

        return $best;
    }

    /**
     * The page of a record's form, null while no screen shows one.
     */
    public static function formUrl(Model $record): ?string
    {
        $key = app(ResourceRegistry::class)->keyOfModel($record::class);
        $base = $key === null ? null : self::baseOf($key);

        return $base !== null && Router::has("{$base}.edit") && self::opens("{$base}.edit")
            ? route("{$base}.edit", ['modelId' => $record->getKey()], absolute: false)
            : null;
    }

    /**
     * Whether a screen shows the page of the route; true for any route that is no page of `Route::noerd()`.
     */
    public static function opens(string $routeName): bool
    {
        $route = Router::getRoutes()->getByName($routeName);
        $screen = Screen::fromRoute($route);

        if ($screen !== null && ! $screen->ofResource()) {
            return app(ScreenAccessService::class)->opensOnScreen($screen);
        }

        if ($route === null || $route->getControllerClass() !== ResourceController::class) {
            return true;
        }

        $page = $route->getActionMethod();
        $isList = in_array($page, self::LIST_PAGES, true);

        if (! $isList && ! in_array($page, self::DETAIL_PAGES, true)) {
            return true;
        }

        $key = self::resourceKeyOf($route);

        if ($key === null) {
            return true;
        }

        $resource = app(ResourceRegistry::class)->get($key);

        return ($isList ? $resource->opensList(ResourceContext::SCREEN) : $resource->opensDetail(ResourceContext::SCREEN)) !== false;
    }
}
