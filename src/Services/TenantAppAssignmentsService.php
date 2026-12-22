<?php

declare(strict_types=1);

namespace Noerd\Services;

use Noerd\Data\ProvisioningResult;
use Noerd\Helpers\TenantSelection;
use Noerd\Models\NoerdApp;
use Noerd\Models\NoerdTenant;

/**
 * Gives tenants apps and takes them away by app name; an unknown app or tenant is a notice, never an error.
 */
final class TenantAppAssignmentsService
{
    /**
     * @param  string|list<string>  $apps
     * @param  string|list<int|string>  $tenants
     */
    public function assign(string|array $apps, string|array $tenants = TenantSelection::ALL, bool $hidden = false): ProvisioningResult
    {
        $result = new ProvisioningResult();
        $appRows = $this->apps($apps, $result);
        $namesTenants = TenantSelection::only() === null;

        foreach ($appRows === [] ? [] : TenantSelection::resolve($tenants, $result) as $tenant) {
            foreach ($appRows as $app) {
                if ($tenant->assignApp($app, $hidden ? ['is_hidden' => true] : [])) {
                    $result->changed("{$app->name} assigned" . ($namesTenants ? " to {$tenant->name}" : '') . ($hidden ? ' (hidden)' : '') . '.');
                }
            }
        }

        return $result;
    }

    /**
     * @param  string|list<string>  $apps
     * @param  string|list<int|string>  $tenants
     */
    public function remove(string|array $apps, string|array $tenants = TenantSelection::ALL): ProvisioningResult
    {
        $result = new ProvisioningResult();
        $appRows = $this->apps($apps, $result);
        $namesTenants = TenantSelection::only() === null;

        foreach ($appRows === [] ? [] : TenantSelection::resolve($tenants, $result) as $tenant) {
            foreach ($appRows as $app) {
                if ($tenant->removeApp($app)) {
                    $result->changed("{$app->name} removed" . ($namesTenants ? " from {$tenant->name}" : '') . '.');
                }
            }
        }

        return $result;
    }

    /**
     * The active apps the tenant does not hold yet.
     *
     * @return list<NoerdApp>
     */
    public function installable(NoerdTenant $tenant): array
    {
        return NoerdApp::query()
            ->where('is_active', true)
            ->whereNotIn('id', $tenant->tenantApps()->pluck('noerd_apps.id'))
            ->orderBy('title')
            ->get()
            ->all();
    }

    /**
     * The names that are no active app of the installation.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    public function unknown(array $names): array
    {
        $wanted = array_values(array_unique(array_map(static fn(string $name): string => mb_strtoupper(mb_trim($name)), $names)));

        if ($wanted === []) {
            return [];
        }

        $known = NoerdApp::query()->where('is_active', true)->namedAny($wanted)->pluck('name')
            ->map(static fn(mixed $name): string => mb_strtoupper((string) $name))->all();

        return array_values(array_diff($wanted, $known));
    }

    /**
     * @param  string|list<string>  $names
     * @return list<NoerdApp>
     */
    private function apps(string|array $names, ProvisioningResult $result): array
    {
        $wanted = array_values(array_unique(array_filter(
            array_map(static fn(mixed $name): string => mb_strtoupper(mb_trim((string) $name)), (array) $names),
            static fn(string $name): bool => $name !== '',
        )));

        $apps = NoerdApp::query()->namedAny($wanted)->get()
            ->keyBy(static fn(NoerdApp $app): string => mb_strtoupper((string) $app->name));

        foreach (array_diff($wanted, $apps->keys()->all()) as $unknown) {
            $result->notice("No app named {$unknown} on this system — skipped.");
        }

        return array_values(array_filter(array_map(static fn(string $name): ?NoerdApp => $apps[$name] ?? null, $wanted)));
    }
}
