<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Illuminate\Support\Str;
use Noerd\Services\TenantAppAssignmentsService;
use Noerd\Services\TenantProvisioningService;

/**
 * Write the migration a command runs at deploy time instead of acting at once; `9001_` sorts after app registrations.
 *
 * @internal
 */
final class ProvisioningMigration
{
    public const PREFIX = '9001_';

    /**
     * The migrator caches a migration by path for the process, so a name is never written twice.
     *
     * @var list<string>
     */
    private static array $written = [];

    /**
     * `keep` marks an assignment down() leaves alone.
     *
     * @param  list<array{action: 'assign'|'remove', apps: list<string>, tenants: string|list<int|string>, hidden?: bool, keep?: bool}>  $operations
     */
    public static function writeAppAssignments(array $operations, string $writtenBy): string
    {
        $up = ['        $apps = app(TenantAppAssignmentsService::class);', ''];
        $down = [];

        foreach ($operations as $operation) {
            $up[] = self::appStatement($operation['action'], $operation['apps'], $operation['tenants'], (bool) ($operation['hidden'] ?? false));
        }

        foreach (array_reverse($operations) as $operation) {
            if ((bool) ($operation['keep'] ?? false)) {
                continue;
            }

            $down[] = self::appStatement($operation['action'] === 'assign' ? 'remove' : 'assign', $operation['apps'], $operation['tenants'], false);
        }

        if ($down !== []) {
            array_unshift($down, '        $apps = app(TenantAppAssignmentsService::class);', '');
        }

        return self::write(
            'assign_tenant_apps',
            TenantAppAssignmentsService::class,
            "Assigns or removes tenant apps. Written by {$writtenBy}.",
            $up,
            $down,
        );
    }

    /**
     * @param  list<string>  $apps
     */
    public static function writeTenantCreation(string $name, ?string $admin, array $apps, string $writtenBy): string
    {
        $arguments = [self::export($name)];

        if ($admin !== null && $admin !== '') {
            $arguments[] = 'admin: ' . self::export($admin);
        }

        if ($apps !== []) {
            $arguments[] = 'apps: ' . self::export($apps);
        }

        return self::write(
            'create_tenant_' . self::slug($name),
            TenantProvisioningService::class,
            "Creates the tenant \"{$name}\" unless it exists. Written by {$writtenBy}.\n * The tenant may have existed before and holds data by now: down() does nothing.",
            ['        app(TenantProvisioningService::class)->ensure(' . implode(', ', $arguments) . ')->report();'],
            [],
        );
    }

    public static function writeTenantDeletion(string $name, string $writtenBy): string
    {
        return self::write(
            'delete_tenant_' . self::slug($name),
            TenantProvisioningService::class,
            "Deletes the tenant \"{$name}\" with everything that belongs to it. Written by {$writtenBy}.\n * A deleted tenant cannot be restored: down() does nothing.",
            ['        app(TenantProvisioningService::class)->delete(' . self::export($name) . ')->report();'],
            [],
        );
    }

    public static function filename(string $what): string
    {
        $moment = now();

        do {
            $filename = self::PREFIX . $moment->format('Y_m_d_His') . "_{$what}.php";
            $moment = $moment->copy()->addSecond();
        } while (file_exists(database_path("migrations/{$filename}")) || in_array(database_path("migrations/{$filename}"), self::$written, true));

        return $filename;
    }

    /**
     * @return list<string>
     */
    public static function written(): array
    {
        return self::$written;
    }

    /**
     * @param  list<string>  $apps
     * @param  string|list<int|string>  $tenants
     */
    private static function appStatement(string $action, array $apps, string|array $tenants, bool $hidden): string
    {
        $arguments = [self::export($apps), self::export($tenants)];

        if ($hidden) {
            $arguments[] = 'hidden: true';
        }

        return "        \$apps->{$action}(" . implode(', ', $arguments) . ')->report();';
    }

    /**
     * @param  list<string>  $up
     * @param  list<string>  $down
     */
    private static function write(string $what, string $serviceClass, string $description, array $up, array $down): string
    {
        $filename = self::filename($what);
        $target = database_path("migrations/{$filename}");

        $content = strtr((string) file_get_contents(StubPaths::resolve('provisioning/migration.stub')), [
            '{{SERVICE_CLASS}}' => $serviceClass,
            '{{DESCRIPTION}}' => str_replace('*/', '* /', $description),
            '{{UP}}' => implode("\n", $up),
            "\n{{DOWN}}" => $down === [] ? '' : "\n" . implode("\n", $down),
        ]);

        if (! is_dir(dirname($target))) {
            mkdir(dirname($target), 0755, true);
        }

        file_put_contents($target, $content);
        self::$written[] = $target;

        return $filename;
    }

    private static function export(mixed $value): string
    {
        if (is_array($value)) {
            return '[' . implode(', ', array_map(self::export(...), $value)) . ']';
        }

        if (is_int($value)) {
            return (string) $value;
        }

        return "'" . addcslashes((string) $value, "'\\") . "'";
    }

    private static function slug(string $name): string
    {
        return Str::slug($name, '_') ?: 'tenant';
    }
}
