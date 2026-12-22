<?php

declare(strict_types=1);

namespace Noerd\Commands;

use Illuminate\Console\Command;

use function Laravel\Prompts\multiselect;

use Noerd\Commands\Concerns\AsksForTenants;
use Noerd\Data\ProvisioningResult;
use Noerd\Helpers\ProvisioningMigration;
use Noerd\Helpers\TenantSelection;
use Noerd\Models\NoerdApp;
use Noerd\Models\NoerdTenant;
use Noerd\Services\TenantAppAssignmentsService;

/**
 * Give tenants apps or take them away, at once or as a migration (--migration).
 */
final class AssignAppsToTenantCommand extends Command
{
    use AsksForTenants;

    protected $signature = 'noerd:assign-apps-to-tenant
                            {--tenant=* : The tenant — its id, its name or "all" (repeatable; needed only while there are several)}
                            {--apps=* : Assign these apps without asking — app names, case-insensitive (--apps=sales --apps=INVENTORY)}
                            {--remove=* : Take these apps away without asking — app names, case-insensitive}
                            {--hidden=* : Of the --apps, assign these hidden (out of the app bar)}
                            {--migration : Write a migration that does it on the next migrate instead of changing anything now}';

    protected $description = 'Assign apps to tenants or remove them — at once, or as a migration (--migration)';

    public function handle(TenantAppAssignmentsService $tenantAppAssignmentsService): int
    {
        $tenants = $this->optionNames('tenant');
        $assign = $this->optionNames('apps');
        $remove = $this->optionNames('remove');
        $hidden = $this->optionNames('hidden');
        $only = TenantSelection::only();

        if ($tenants === [] && $only instanceof NoerdTenant) {
            $tenants = [(string) $only->id];
        }

        if ($tenants === [] && ! $this->input->isInteractive()) {
            $this->error('Non-interactive run: pass --tenant (an id, a name or "all") and --apps or --remove.');

            return self::FAILURE;
        }

        $unknown = $tenantAppAssignmentsService->unknown([...$assign, ...$remove, ...$hidden]);

        if ($unknown !== []) {
            $this->error('Unknown or inactive app(s): ' . implode(', ', $unknown) . ' — nothing was changed.');

            return self::FAILURE;
        }

        $notAssigned = array_diff(array_map(mb_strtoupper(...), $hidden), array_map(mb_strtoupper(...), $assign));

        if ($notAssigned !== []) {
            $this->error('--hidden names apps that --apps does not assign: ' . implode(', ', $notAssigned) . '.');

            return self::FAILURE;
        }

        if ($assign !== [] || $remove !== []) {
            return $this->perform($tenantAppAssignmentsService, $this->operations($assign, $remove, $hidden), $tenants);
        }

        return $this->interactive($tenantAppAssignmentsService, $tenants);
    }

    /**
     * The interactive selection: the apps ticked are the ones the tenant ends up with.
     *
     * @param  list<string>  $tenants
     */
    private function interactive(TenantAppAssignmentsService $tenantAppAssignmentsService, array $tenants): int
    {
        if (count($tenants) > 1 || TenantSelection::isAll($tenants)) {
            $this->error('The interactive selection works on one tenant — pass --apps or --remove for several.');

            return self::FAILURE;
        }

        $tenant = $tenants === [] ? $this->selectTenant('Select a tenant:') : $this->findTenant($tenants[0]);

        if (! $tenant instanceof NoerdTenant) {
            return self::FAILURE;
        }

        $allApps = NoerdApp::query()->where('is_active', true)->orderBy('title')->get();

        if ($allApps->isEmpty()) {
            $this->error('No active apps found.');

            return self::FAILURE;
        }

        $currentIds = $tenant->tenantApps()->pluck('noerd_apps.id')->map(fn(mixed $id): int => (int) $id)->all();

        if (TenantSelection::only() === null) {
            $this->info("Apps of {$tenant->name}");
        }

        $this->comment('Use ↑/↓ to navigate, Space to select/deselect, Enter to confirm');

        $selectedIds = array_map('intval', multiselect(
            label: 'Select apps to assign:',
            options: $allApps->mapWithKeys(fn(NoerdApp $app): array => [$app->id => "{$app->title} ({$app->name})"])->all(),
            default: $currentIds,
            scroll: 10,
            required: false,
        ));

        $added = $allApps->whereIn('id', array_diff($selectedIds, $currentIds))->pluck('name')->map(fn(mixed $name): string => (string) $name)->values()->all();
        $removed = $allApps->whereIn('id', array_diff($currentIds, $selectedIds))->pluck('name')->map(fn(mixed $name): string => (string) $name)->values()->all();

        if ($added === [] && $removed === []) {
            $this->comment('No changes were made.');

            return self::SUCCESS;
        }

        return $this->perform($tenantAppAssignmentsService, $this->operations($added, $removed, []), [(string) $tenant->id]);
    }

    /**
     * @param  list<array{action: 'assign'|'remove', apps: list<string>, hidden?: bool}>  $operations
     * @param  list<string>  $tenants
     */
    private function perform(TenantAppAssignmentsService $tenantAppAssignmentsService, array $operations, array $tenants): int
    {
        if ($this->option('migration')) {
            $selection = $this->portableTenants($tenants);

            if ($selection === null) {
                return self::FAILURE;
            }

            $filename = ProvisioningMigration::writeAppAssignments(
                array_map(fn(array $operation): array => [...$operation, 'tenants' => $selection], $operations),
                'php artisan noerd:assign-apps-to-tenant',
            );

            $this->info("Migration written: database/migrations/{$filename}");
            $this->comment('Commit it — php artisan migrate applies it on every system.');

            return self::SUCCESS;
        }

        $selection = $this->localTenants($tenants);

        if ($selection === null) {
            return self::FAILURE;
        }

        $result = new ProvisioningResult();

        foreach ($operations as $operation) {
            $result->merge($operation['action'] === 'assign'
                ? $tenantAppAssignmentsService->assign($operation['apps'], $selection, (bool) ($operation['hidden'] ?? false))
                : $tenantAppAssignmentsService->remove($operation['apps'], $selection));
        }

        foreach ($result->changes() as $change) {
            $this->info($change);
        }

        if ($result->changes() === []) {
            $this->comment('No changes were made.');
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $assign
     * @param  list<string>  $remove
     * @param  list<string>  $hidden
     * @return list<array{action: 'assign'|'remove', apps: list<string>, hidden?: bool}>
     */
    private function operations(array $assign, array $remove, array $hidden): array
    {
        $hiddenKeys = array_map(mb_strtoupper(...), $hidden);
        $visible = array_values(array_filter($assign, fn(string $app): bool => ! in_array(mb_strtoupper($app), $hiddenKeys, true)));
        $concealed = array_values(array_filter($assign, fn(string $app): bool => in_array(mb_strtoupper($app), $hiddenKeys, true)));

        return array_values(array_filter([
            $visible !== [] ? ['action' => 'assign', 'apps' => $visible] : null,
            $concealed !== [] ? ['action' => 'assign', 'apps' => $concealed, 'hidden' => true] : null,
            $remove !== [] ? ['action' => 'remove', 'apps' => $remove] : null,
        ]));
    }
}
