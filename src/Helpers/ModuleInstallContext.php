<?php

declare(strict_types=1);

namespace Noerd\Helpers;

/**
 * Marks a dependency module's install run, which must never ask its own tenant questions.
 *
 * @internal
 */
final class ModuleInstallContext
{
    private static int $depth = 0;

    /** @var array<int, string> */
    private static array $deferredNpmPackages = [];

    private static bool $deferredNpmBuild = false;

    public static function asDependency(callable $callback): mixed
    {
        self::$depth++;

        try {
            return $callback();
        } finally {
            self::$depth--;
        }
    }

    public static function isDependencyInstall(): bool
    {
        return self::$depth > 0;
    }

    /**
     * Hand npm work to the outer install: running node halfway would build an incomplete project.
     *
     * @param  array<int, string>  $packages
     */
    public static function deferNpm(array $packages = [], bool $build = false): void
    {
        self::$deferredNpmPackages = array_values(array_unique([...self::$deferredNpmPackages, ...$packages]));
        self::$deferredNpmBuild = self::$deferredNpmBuild || $build;
    }

    public static function hasDeferredNpm(): bool
    {
        return self::$deferredNpmPackages !== [] || self::$deferredNpmBuild;
    }

    /**
     * @return array<int, string>
     */
    public static function takeDeferredNpmPackages(): array
    {
        $packages = self::$deferredNpmPackages;
        self::$deferredNpmPackages = [];

        return $packages;
    }

    public static function takeDeferredNpmBuild(): bool
    {
        $build = self::$deferredNpmBuild;
        self::$deferredNpmBuild = false;

        return $build;
    }

    public static function reset(): void
    {
        self::$depth = 0;
        self::$deferredNpmPackages = [];
        self::$deferredNpmBuild = false;
    }
}
