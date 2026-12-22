<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Illuminate\Http\Request;

/**
 * A block marked `submenu: true` shows as one sidebar entry that opens its own entries.
 *
 * @internal
 */
final class NavigationSubmenus
{
    /**
     * A block whose entries were all filtered out renders nothing.
     *
     * @param  array<string, mixed>  $block
     */
    public static function isSubmenu(array $block): bool
    {
        return ($block['submenu'] ?? false) === true
            && is_array($block['entries'] ?? null)
            && $block['entries'] !== [];
    }

    /**
     * The key of the first sub-navigation holding the page of the request.
     *
     * @param  array<int|string, mixed>  $blocks
     */
    public static function activeIndex(array $blocks, Request $request): int|string|null
    {
        foreach ($blocks as $key => $block) {
            if (! is_array($block) || ! self::isSubmenu($block)) {
                continue;
            }

            foreach ($block['entries'] as $navi) {
                if (is_array($navi) && self::isActiveEntry($navi, $request)) {
                    return $key;
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $navi
     */
    public static function isActiveEntry(array $navi, Request $request): bool
    {
        if (isset($navi['url']) && is_string($navi['url'])) {
            return $request->is(mb_ltrim($navi['url'], '/'));
        }

        $route = $navi['route'] ?? null;

        return is_string($route) && $route !== '' && $request->routeIs($route);
    }
}
