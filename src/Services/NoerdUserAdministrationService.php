<?php

declare(strict_types=1);

namespace Noerd\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * What an administrator may do to another person's account beyond its memberships.
 *
 * @internal
 */
class NoerdUserAdministrationService
{
    /**
     * The target account, proven manageable; the id comes from the browser.
     */
    public function authorizeTarget(?NoerdUser $admin, int|string $userId): NoerdUser
    {
        if (! $admin instanceof NoerdUser || ! (AccessHelper::isAdmin($admin) || AccessHelper::isSuperAdmin($admin))) {
            throw new HttpException(403);
        }

        $target = NoerdUser::find($userId);

        if (! $target instanceof NoerdUser) {
            throw new HttpException(404);
        }

        if (AccessHelper::isSuperAdmin($admin)) {
            return $target;
        }

        // Never editable by a tenant admin, even when attached to one of their tenants.
        if ($target->isSuperAdmin()) {
            throw new HttpException(403);
        }

        $adminTenantIds = $admin->adminTenants()->pluck('noerd_tenants.id');

        if (! $target->tenants()->whereIn('noerd_tenants.id', $adminTenantIds)->exists()) {
            throw new HttpException(403);
        }

        return $target;
    }

    /**
     * Only a super admin, and never their own: the profile asks for the current one.
     */
    public function canSetPassword(NoerdUser $admin, NoerdUser $user): bool
    {
        return NoerdAuth::passwordLoginEnabled() && AccessHelper::isSuperAdmin($admin) && ! $user->is($admin);
    }

    /**
     * Set the password and sign the remembered sessions out.
     */
    public function setPassword(NoerdUser $admin, NoerdUser $user, string $password): void
    {
        if (! $this->canSetPassword($admin, $user)) {
            throw new HttpException(403);
        }

        $user->password = Hash::make($password);
        $user->setRememberToken(Str::random(60));
        $user->save();
    }

    /**
     * Only a super admin deletes an account, never their own and never another super admin's.
     */
    public function canDeleteAccount(NoerdUser $admin, NoerdUser $user): bool
    {
        return AccessHelper::isSuperAdmin($admin) && ! $user->is($admin) && ! $user->isSuperAdmin();
    }

    public function belongsToSelectedTenant(int|string $userId): bool
    {
        $tenantId = TenantHelper::currentTenantId();

        return $tenantId !== null
            && NoerdUser::query()->whereKey($userId)->whereHas('tenants', fn($tenants) => $tenants->whereKey($tenantId))->exists();
    }

    /**
     * End the membership through the tenant, so the modules hear it; the account stays.
     */
    public function removeFromTenant(NoerdUser $user, NoerdTenant $tenant): void
    {
        $tenant->removeMember($user);
    }

    public function deleteAccount(NoerdUser $admin, NoerdUser $user): void
    {
        if (! $this->canDeleteAccount($admin, $user)) {
            throw new HttpException(403);
        }

        DB::transaction(function () use ($user): void {
            foreach ($user->tenants()->get() as $tenant) {
                $tenant->removeMember($user);
            }

            $user->delete();
        });
    }
}
