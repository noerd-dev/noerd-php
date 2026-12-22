<?php

declare(strict_types=1);

namespace Noerd\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

use Noerd\Commands\Concerns\ResolvesNoerdUser;
use Noerd\Enums\Profile;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Services\TenantProvisioningService;

/**
 * Creates or promotes an administrator and grants or revokes the super admin flag, which no screen may change.
 */
final class AdminCommand extends Command
{
    use ResolvesNoerdUser;

    protected $signature = 'noerd:admin
                            {user? : The ID, e-mail address or username of an existing user; left out, a new user is created}
                            {--name= : The name of the new user}
                            {--email= : The e-mail address of the new user}
                            {--password= : The password of the new user}
                            {--super-admin : Also grant the installation-wide super admin flag}
                            {--revoke-super-admin : Only withdraw the super admin flag of the user}
                            {--force : Withdraw the flag even from the last super admin of the installation}';

    protected $description = 'Create an admin user or give an existing user the admin profile on all their tenants; grant or revoke the super admin flag';

    public function handle(TenantProvisioningService $tenantProvisioningService): int
    {
        $identifier = $this->argument('user');

        if ($this->option('super-admin') && $this->option('revoke-super-admin')) {
            $this->error('Pass --super-admin or --revoke-super-admin, not both.');

            return self::FAILURE;
        }

        if ($this->option('revoke-super-admin')) {
            $user = $identifier === null ? null : $this->resolveNoerdUser((string) $identifier);

            return $user === null ? $this->unknown((string) $identifier) : $this->revoke($user);
        }

        if ($identifier === null) {
            $tenantProvisioningService->createFirst();
            $user = $this->create();
        } else {
            $user = $this->resolveNoerdUser((string) $identifier);

            if ($user === null) {
                return $this->unknown((string) $identifier);
            }
        }

        if ($user === null) {
            return self::FAILURE;
        }

        if ($this->option('super-admin')) {
            $this->grant($user);
        }

        return $this->promote($user);
    }

    private function create(): ?NoerdUser
    {
        $name = $this->option('name') ?: text(label: 'What is the user\'s name?', required: true);
        $email = $this->option('email');
        $exists = fn(string $value): bool => NoerdUser::findByEmail($value) !== null || NoerdUser::findForLogin($value) !== null;

        if (empty($email)) {
            $email = text(
                label: 'What is the user\'s email?',
                required: true,
                validate: fn(string $value): ?string => match (true) {
                    ! filter_var($value, FILTER_VALIDATE_EMAIL) => 'Please enter a valid email address.',
                    $exists($value) => 'A user with this email already exists.',
                    default => null,
                },
            );
        } elseif (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('Please enter a valid email address.');

            return null;
        } elseif ($exists($email)) {
            $this->error('A user with this email already exists.');

            return null;
        }

        $passwordValue = $this->option('password');

        if (empty($passwordValue)) {
            $passwordValue = password(
                label: 'Enter a password (minimum 8 characters)',
                required: true,
                validate: fn(string $value): ?string => mb_strlen($value) < 8 ? 'Password must be at least 8 characters.' : null,
            );
        } elseif (mb_strlen($passwordValue) < 8) {
            $this->error('Password must be at least 8 characters.');

            return null;
        }

        // The `hashed` cast hashes on assignment: never hash twice.
        $user = NoerdUser::create(['name' => $name, 'email' => $email, 'password' => $passwordValue]);
        $this->info("User '{$user->name}' created.");

        return $user;
    }

    /**
     * A user without any membership is attached to every tenant first.
     */
    private function promote(NoerdUser $user): int
    {
        $this->info("Processing user: {$user->name} ({$user->loginName()})");

        $isAlreadyAdmin = $user->isAdminOfAnyTenant();
        if ($isAlreadyAdmin) {
            $this->warn('User is already an admin. Ensuring tenant assignment is correct...');
        }

        if ($user->tenants()->doesntExist()) {
            foreach (NoerdTenant::query()->orderBy('id')->get() as $tenant) {
                $tenant->addMember($user, null);
            }
        }

        $memberTenantIds = $this->tenantIds($user->tenants());
        $adminTenantIds = $this->tenantIds($user->tenants()->wherePivot('profile_key', Profile::Admin->value));

        $tenants = NoerdTenant::query()->whereIn('id', $memberTenantIds)->orderBy('id')->get();
        $this->info("User has access to {$tenants->count()} tenant(s).");

        $granted = 0;

        foreach ($tenants as $tenant) {
            if (in_array($tenant->id, $adminTenantIds, true)) {
                $this->line("  - User already has ADMIN access for tenant: {$tenant->name}");

                continue;
            }

            $tenant->setMemberProfile($user, Profile::Admin->value);
            $granted++;
            $this->info("  Granted ADMIN access for tenant: {$tenant->name}");
        }

        $selected = $tenants->first(fn(NoerdTenant $tenant): bool => $tenant->id === $user->selected_tenant_id)
            ?? $tenants->first();

        if ($selected) {
            $user->selected_tenant_id = $selected->id;
            $user->save();
        } else {
            $this->warn('No tenants found to assign as selected_tenant_id.');
        }

        $this->line("- ADMIN access granted: {$granted}");

        $user->refresh();
        if (! $user->isAdminOfAnyTenant()) {
            $this->error('Failed to make user admin. Please check the database.');

            return self::FAILURE;
        }

        $this->info($isAlreadyAdmin
            ? "User {$user->name} remains an admin. Tenant assignment verified."
            : "User {$user->name} is now an admin with access to Setup!");

        return self::SUCCESS;
    }

    private function grant(NoerdUser $user): void
    {
        if ($user->isSuperAdmin()) {
            $this->warn("User '{$user->name}' ({$user->loginName()}) already is a super admin.");

            return;
        }

        $user->super_admin = true;
        $user->save();

        $this->info("User '{$user->name}' ({$user->loginName()}) is now a super admin.");
    }

    private function revoke(NoerdUser $user): int
    {
        if (! $user->isSuperAdmin()) {
            $this->warn("User '{$user->name}' ({$user->loginName()}) is not a super admin.");

            return self::SUCCESS;
        }

        // Without a super admin only the console grants one again.
        $isLast = NoerdUser::query()->where('super_admin', true)->whereKeyNot($user->id)->doesntExist();

        if ($isLast && ! $this->option('force')) {
            $this->error("User '{$user->name}' ({$user->loginName()}) is the last super admin of this installation. Pass --force to revoke anyway.");

            return self::FAILURE;
        }

        $user->super_admin = false;
        $user->save();

        $this->info("User '{$user->name}' ({$user->loginName()}) is no longer a super admin.");

        return self::SUCCESS;
    }

    private function unknown(string $identifier): int
    {
        $this->error($identifier === '' ? 'Name the user whose super admin flag is withdrawn.' : "User '{$identifier}' not found.");

        return self::FAILURE;
    }

    /**
     * @param  BelongsToMany<NoerdTenant, NoerdUser>  $memberships
     * @return list<int>
     */
    private function tenantIds(BelongsToMany $memberships): array
    {
        return $memberships->pluck('noerd_tenants.id')->map(fn($id): int => (int) $id)->values()->all();
    }
}
