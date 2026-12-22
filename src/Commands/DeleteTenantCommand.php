<?php

declare(strict_types=1);

namespace Noerd\Commands;

use Illuminate\Console\Command;
use Noerd\Commands\Concerns\AsksForTenants;
use Noerd\Helpers\ProvisioningMigration;
use Noerd\Models\NoerdTenant;
use Noerd\Services\TenantProvisioningService;

final class DeleteTenantCommand extends Command
{
    use AsksForTenants;

    protected $signature = 'noerd:delete-tenant
                            {--tenant= : The tenant — its id or its name (required in non-interactive runs)}
                            {--force : Delete without asking (required in non-interactive runs)}
                            {--migration : Write a migration that deletes the tenant on the next migrate instead of deleting it now}';

    protected $description = 'Delete a tenant with everything that belongs to it — at once, or as a migration (--migration)';

    public function handle(TenantProvisioningService $tenantProvisioningService): int
    {
        $option = mb_trim((string) $this->option('tenant'));

        if ($option === '' && ! $this->input->isInteractive()) {
            $this->error('Non-interactive run: pass --tenant (an id or a name).');

            return self::FAILURE;
        }

        $tenant = $option === '' ? $this->selectTenant('Which tenant should be deleted?') : $this->findTenant($option);

        if (! $tenant instanceof NoerdTenant) {
            return self::FAILURE;
        }

        if ($this->option('migration')) {
            $filename = ProvisioningMigration::writeTenantDeletion((string) $tenant->name, 'php artisan noerd:delete-tenant');

            $this->info("Migration written: database/migrations/{$filename}");
            $this->comment('Commit it — php artisan migrate deletes the tenant on every system that holds it.');

            return self::SUCCESS;
        }

        if (! $this->option('force')) {
            if (! $this->input->isInteractive()) {
                $this->error('Non-interactive run: pass --force to delete the tenant.');

                return self::FAILURE;
            }

            $members = $tenant->users()->count();
            $this->warn("{$tenant->name} (ID {$tenant->id}) has {$members} member(s). Its records are deleted with it; the accounts stay.");

            if (! $this->confirm("Delete the tenant {$tenant->name}?", false)) {
                $this->comment('Nothing was deleted.');

                return self::SUCCESS;
            }
        }

        $tenantProvisioningService->delete((int) $tenant->id);

        $this->info("Tenant '{$tenant->name}' deleted.");

        return self::SUCCESS;
    }
}
