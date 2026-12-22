<?php

declare(strict_types=1);

namespace Noerd\Commands\Concerns;

use Illuminate\Console\Command;

use function Laravel\Prompts\multiselect;
use function Laravel\Prompts\search;
use function Laravel\Prompts\select;

use Noerd\Data\ProvisioningResult;
use Noerd\Helpers\TenantSelection;
use Noerd\Models\NoerdApp;
use Noerd\Models\NoerdTenant;
use RuntimeException;

/**
 * How every command names tenants: an id, a name or `all`.
 */
trait AsksForTenants
{
    /**
     * All tenants or the picked ones, written as names: a name travels between systems, an id does not.
     *
     * @return string|list<string>
     */
    protected function askTenantSelection(string $appKey): string|array
    {
        $tenants = NoerdTenant::query()->orderBy('name')->get();

        if ($tenants->isEmpty()) {
            return TenantSelection::ALL;
        }

        $scope = select(
            label: "Which tenants should get '{$appKey}'?",
            options: [
                TenantSelection::ALL => 'All tenants (on every system the migration runs on)',
                'some' => 'Choose tenants',
            ],
            default: TenantSelection::ALL,
        );

        if ($scope === TenantSelection::ALL) {
            return TenantSelection::ALL;
        }

        $current = NoerdApp::query()->namedAny([$appKey])->first()?->tenants()->pluck('noerd_tenants.id')->map(fn(mixed $id): int => (int) $id)->all() ?? [];

        $selected = array_map('intval', multiselect(
            label: "Which tenants should '{$appKey}' be assigned to?",
            options: $tenants->mapWithKeys(fn(NoerdTenant $tenant): array => [
                $tenant->id => $tenant->name . (in_array((int) $tenant->id, $current, true) ? ' [already assigned]' : ''),
            ])->all(),
            default: $tenants->pluck('id')->all(),
            required: false,
        ));

        return $tenants->whereIn('id', $selected)->pluck('name')->map(fn(mixed $name): string => (string) $name)->values()->all();
    }

    /**
     * The values of a repeatable option without blanks and repetitions.
     *
     * @return list<string>
     */
    protected function optionNames(string $option): array
    {
        return array_values(array_unique(array_filter(
            array_map(static fn(mixed $value): string => mb_trim((string) $value), (array) $this->option($option)),
            static fn(string $value): bool => $value !== '',
        )));
    }

    protected function findTenant(string $tenant): ?NoerdTenant
    {
        $result = new ProvisioningResult();
        $found = TenantSelection::one(TenantSelection::typed($tenant), $result);

        foreach ($result->notices() as $notice) {
            $this->error($notice);
        }

        return $found;
    }

    /**
     * The tenants of this system, null as soon as one is unknown.
     *
     * @param  list<string>  $tenants
     * @return string|list<int>|null
     */
    protected function localTenants(array $tenants): string|array|null
    {
        if (TenantSelection::isAll($tenants)) {
            if (NoerdTenant::query()->exists()) {
                return TenantSelection::ALL;
            }

            $this->error('No tenants found.');

            return null;
        }

        $found = array_map($this->findTenant(...), $tenants);

        if (in_array(null, $found, true)) {
            $this->error('Nothing was changed.');

            return null;
        }

        return array_values(array_unique(array_map(fn(NoerdTenant $tenant): int => (int) $tenant->id, $found)));
    }

    /**
     * The tenants as a migration names them on every system: an id is written as its name.
     *
     * @param  list<string>  $tenants
     * @return string|list<string>|null
     */
    protected function portableTenants(array $tenants): string|array|null
    {
        if (TenantSelection::isAll($tenants)) {
            return TenantSelection::ALL;
        }

        $names = [];

        foreach ($tenants as $tenant) {
            $id = TenantSelection::typed($tenant);
            $name = is_int($id) ? NoerdTenant::query()->find($id)?->name : $tenant;

            if ($name === null) {
                $this->error("No tenant with id {$tenant} on this system — name it instead. No migration was written.");

                return null;
            }

            $names[] = (string) $name;
        }

        return array_values(array_unique($names));
    }

    /**
     * A search instead of a list once there are more than ten.
     */
    protected function selectTenant(string $label): ?NoerdTenant
    {
        $tenants = NoerdTenant::query()->withCount('tenantApps')->orderBy('name')->get();

        if ($tenants->isEmpty()) {
            $this->error('No tenants found.');

            return null;
        }

        $choices = $tenants->mapWithKeys(fn(NoerdTenant $tenant): array => [
            $tenant->id => "{$tenant->name} (ID: {$tenant->id}, Apps: {$tenant->tenant_apps_count})",
        ])->all();

        $selected = $tenants->count() > 10
            ? search(
                label: $label,
                options: fn(string $query): array => array_filter($choices, fn(string $choice): bool => $query === '' || str_contains(mb_strtolower($choice), mb_strtolower($query))),
                placeholder: 'Type to search tenants...',
            )
            : select(label: $label, options: $choices);

        return $tenants->firstWhere('id', (int) $selected);
    }

    protected function runWrittenMigration(string $filename): void
    {
        if ($this->callSilently('migrate', ['--path' => database_path("migrations/{$filename}"), '--realpath' => true, '--force' => true]) !== Command::SUCCESS) {
            throw new RuntimeException("The migration {$filename} did not complete. Run: php artisan migrate");
        }
    }
}
