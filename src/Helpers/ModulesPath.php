<?php

declare(strict_types=1);

namespace Noerd\Helpers;

/**
 * The directory of a project's local modules; every path to a module is built here.
 *
 * @internal
 */
final class ModulesPath
{
    /**
     * Whether the project uses modules (`noerd.generators.search_modules`).
     */
    public static function projectUsesModules(): bool
    {
        return (bool) config('noerd.generators.search_modules', false);
    }

    /**
     * The modules directory relative to the project root, without slashes around it.
     */
    public static function relative(): string
    {
        $configured = mb_trim((string) (config('noerd.generators.modules_path') ?? ''), '/');

        return $configured !== '' ? $configured : 'app-modules';
    }

    public static function absolute(string $path = ''): string
    {
        $path = mb_ltrim($path, '/');

        return base_path(self::relative() . ($path !== '' ? '/' . $path : ''));
    }
}
