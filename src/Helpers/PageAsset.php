<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Illuminate\Foundation\Vite;
use Noerd\Enums\ScreenKind;

/**
 * The Vite manifest chunk of a page, so the browser loads it together with the app.
 *
 * @internal
 */
final class PageAsset
{
    /** @var array<string, array<string, array<string, mixed>>> */
    private static array $manifests = [];

    /**
     * Null while the Vite dev server runs or without a build; a screen without a file of its own is the generic page of its kind.
     */
    public static function forPage(?string $component, string $buildDirectory = 'build', mixed $kind = null): ?string
    {
        if ($component === null || $component === '' || app(Vite::class)->isRunningHot()) {
            return null;
        }

        $manifest = self::manifest(public_path($buildDirectory . '/manifest.json'));
        $generic = self::genericOf(is_string($kind) ? ScreenKind::tryFrom($kind) : null);

        return self::resolve($component, $manifest) ?? ($generic === null ? null : self::resolve($generic, $manifest));
    }

    /**
     * @param  array<string, array<string, mixed>>  $manifest
     */
    public static function resolve(string $component, array $manifest): ?string
    {
        if (! preg_match('#^[A-Za-z0-9_\-]+(/[A-Za-z0-9_\-]+)*$#', $component)) {
            return null;
        }

        $chunks = array_filter(
            $manifest,
            fn(array $chunk): bool => ($chunk['isEntry'] ?? false) || ($chunk['isDynamicEntry'] ?? false),
        );

        $host = HostFrontend::PAGES . "/{$component}.tsx";

        if (isset($chunks[$host])) {
            return $host;
        }

        if (str_contains($component, '/')) {
            [$prefix, $rest] = explode('/', $component, 2);
            $module = self::modulePages($chunks, $rest);

            // `sales-portal/PortalHome` of a module that keeps one folder per app: `pages/portal/PortalHome.tsx`.
            if ($module === [] && str_contains($prefix, '-')) {
                $module = self::modulePages($chunks, mb_substr($prefix, mb_strpos($prefix, '-') + 1) . "/{$rest}");
            }

            if (count($module) === 1) {
                return $module[0];
            }

            if (count($module) > 1) {
                return null;
            }
        }

        $core = array_values(array_filter(
            self::keysEndingWith($chunks, "/pages/{$component}.tsx"),
            fn(string $key): bool => ! str_contains('/' . $key, '/resources/js/'),
        ));

        return count($core) === 1 ? $core[0] : null;
    }

    /**
     * Forget the manifests read so far, e.g. after a deploy.
     */
    public static function flush(): void
    {
        self::$manifests = [];
    }

    /**
     * @param  array<string, array<string, mixed>>  $chunks
     * @return list<string>
     */
    private static function modulePages(array $chunks, string $page): array
    {
        return array_values(array_filter(
            self::keysEndingWith($chunks, '/' . HostFrontend::MODULE_FOLDER . "/pages/{$page}.tsx"),
            // The same folder of the host itself holds pages of its own frontend.
            fn(string $key): bool => ! str_starts_with($key, HostFrontend::MODULE_FOLDER . '/'),
        ));
    }

    private static function genericOf(?ScreenKind $kind): ?string
    {
        return match ($kind) {
            ScreenKind::List => 'noerd/ResourceList',
            ScreenKind::Detail, ScreenKind::Settings => 'noerd/ResourceDetail',
            ScreenKind::Dashboard => 'noerd/Dashboard',
            default => null,
        };
    }

    /**
     * @param  array<string, array<string, mixed>>  $chunks
     * @return list<string>
     */
    private static function keysEndingWith(array $chunks, string $suffix): array
    {
        return array_values(array_filter(
            array_keys($chunks),
            fn(string $key): bool => str_ends_with('/' . $key, $suffix),
        ));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function manifest(string $path): array
    {
        if (! is_file($path)) {
            return [];
        }

        $key = $path . '|' . filemtime($path);

        if (! isset(self::$manifests[$key])) {
            $decoded = json_decode((string) file_get_contents($path), true);
            self::$manifests = [$key => is_array($decoded) ? $decoded : []];
        }

        return self::$manifests[$key];
    }
}
