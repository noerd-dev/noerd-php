<?php

declare(strict_types=1);

namespace Noerd\Http;

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use Noerd\Data\Screen;
use Noerd\Enums\ScreenKind;

/**
 * Where the page of a dialog without a resource is served.
 *
 * @internal
 */
final class DialogRoutes
{
    /**
     * The name of the route that shows the dialog, or null while no `Route::noerd()` line serves it.
     */
    public static function nameOf(string $dialogClass): ?string
    {
        $dialogClass = mb_ltrim($dialogClass, '\\');

        foreach (Router::getRoutes()->getRoutes() as $route) {
            $screen = Screen::fromRoute($route);

            if ($screen?->kind === ScreenKind::Dialog && $screen->owner === $dialogClass && $screen->base !== null && $route->getName() === $screen->base) {
                return $screen->base;
            }
        }

        return null;
    }
}
