<?php

declare(strict_types=1);

namespace Noerd\Helpers;

/**
 * The idempotent migration that registers a tenant app, rendered from the module's stub.
 *
 * @internal
 */
final class TenantAppMigration
{
    /**
     * Undated, so it sorts after every package migration and `noerd_apps` exists.
     */
    public static function filename(string $moduleKey): string
    {
        return "9000_01_01_000000_add_{$moduleKey}_tenant_app.php";
    }

    public static function pattern(string $moduleKey): string
    {
        return database_path("migrations/*_add_{$moduleKey}_tenant_app.php");
    }

    public static function write(string $stubPath, string $moduleKey, string $appName, string $title, string $icon, string $route): string
    {
        $filename = self::filename($moduleKey);
        $targetPath = database_path("migrations/{$filename}");
        $escape = static fn(string $value): string => addcslashes($value, "'\\");

        $content = str_replace(
            ['{{APP_TITLE}}', '{{APP_NAME}}', '{{APP_ICON}}', '{{APP_ROUTE}}'],
            [$escape($title), $escape($appName), $escape($icon), $escape($route)],
            (string) file_get_contents($stubPath),
        );

        if (! is_dir(dirname($targetPath))) {
            mkdir(dirname($targetPath), 0755, true);
        }

        file_put_contents($targetPath, $content);

        return $filename;
    }
}
