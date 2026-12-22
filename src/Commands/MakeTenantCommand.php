<?php

declare(strict_types=1);

namespace Noerd\Commands;

use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

use function Laravel\Prompts\text;

use Noerd\Helpers\ProvisioningMigration;
use Noerd\Helpers\Tenancy;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Services\TenantAppAssignmentsService;
use Noerd\Services\TenantProvisioningService;

/**
 * Create a tenant, at once or as a migration (--migration).
 */
final class MakeTenantCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'noerd:make-tenant
                            {--name= : The name of the tenant}
                            {--admin= : The sign-in name of the account that administers the new tenant}
                            {--apps=* : Apps the new tenant gets — app names, case-insensitive}
                            {--migration : Write a migration that creates the tenant on the next migrate instead of creating it now}';

    /**
     * @var string
     */
    protected $description = 'Create a new tenant — at once, or as a migration (--migration)';

    public function handle(TenantProvisioningService $tenantProvisioningService): int
    {
        $migration = (bool) $this->option('migration');

        if (! $migration && ! Tenancy::enabled() && NoerdTenant::query()->exists()) {
            $this->error('No further tenant can be created: set NOERD_TENANTS=true in the environment to allow it.');

            return self::FAILURE;
        }

        $name = $this->tenantName();

        if ($name === null) {
            return self::FAILURE;
        }

        $admin = mb_trim((string) $this->option('admin'));
        $apps = array_values(array_unique(array_filter(array_map(
            static fn(mixed $app): string => mb_trim((string) $app),
            (array) $this->option('apps'),
        ), static fn(string $app): bool => $app !== '')));

        $unknown = app(TenantAppAssignmentsService::class)->unknown($apps);

        if ($unknown !== []) {
            $this->error('Unknown or inactive app(s): ' . implode(', ', $unknown) . ' — no tenant was created.');

            return self::FAILURE;
        }

        if ($migration) {
            $filename = ProvisioningMigration::writeTenantCreation($name, $admin !== '' ? $admin : null, $apps, 'php artisan noerd:make-tenant');

            $this->info("Migration written: database/migrations/{$filename}");
            $this->comment('Commit it — php artisan migrate creates the tenant on every system that lacks it.');

            return self::SUCCESS;
        }

        $user = null;

        if ($admin !== '') {
            $user = NoerdUser::findForLogin($admin);

            if (! $user instanceof NoerdUser) {
                $this->error("No account signs in as \"{$admin}\" — no tenant was created.");

                return self::FAILURE;
            }
        }

        try {
            $tenant = $tenantProvisioningService->create($name, $user, $apps);
        } catch (ValidationException $exception) {
            $this->error((string) collect($exception->errors())->flatten()->first());

            return self::FAILURE;
        }

        $this->info("Tenant '{$tenant->name}' created (ID {$tenant->id}).");

        return self::SUCCESS;
    }

    private static function nameError(string $name): ?string
    {
        return match (true) {
            mb_strlen($name) < 3 => 'Tenant name must be at least 3 characters.',
            mb_strlen($name) > 50 => 'Tenant name must be at most 50 characters.',
            default => null,
        };
    }

    private function tenantName(): ?string
    {
        $name = $this->option('name');

        if (empty($name)) {
            return text(
                label: 'What is the tenant name?',
                placeholder: 'Default',
                default: 'Default',
                hint: 'A unique name to identify environment (Dev, Production) or organizational unit (Site A, Site B)',
                required: true,
                validate: fn(string $value): ?string => self::nameError($value),
            );
        }

        $error = self::nameError((string) $name);

        if ($error !== null) {
            $this->error($error);

            return null;
        }

        return (string) $name;
    }
}
