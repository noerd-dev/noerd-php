<?php

declare(strict_types=1);

namespace Noerd\Helpers;

/**
 * The URL prefix of noerd in the host application; route names never carry it.
 */
final class RoutePrefix
{
    /**
     * The configured prefix without slashes, '' at the root.
     */
    public static function prefix(): string
    {
        return mb_trim((string) config('noerd.routes.prefix', 'noerd'), '/');
    }

    public static function path(string $path = ''): string
    {
        $path = mb_trim($path, '/');
        $prefix = self::prefix();

        if ($prefix === '') {
            return $path;
        }

        return $path === '' ? $prefix : $prefix . '/' . $path;
    }

    /**
     * With an empty prefix only the apps overview and the setup can be told apart.
     */
    public static function owns(string $path): bool
    {
        $path = mb_trim((string) parse_url($path, PHP_URL_PATH), '/');
        $prefix = self::prefix();

        if ($prefix === '') {
            $first = explode('/', $path)[0];

            return in_array($first, ['apps', 'setup'], true);
        }

        return $path === $prefix || str_starts_with($path, $prefix . '/');
    }
}
