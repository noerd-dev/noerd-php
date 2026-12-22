<?php

declare(strict_types=1);

namespace Noerd\Services;

use Illuminate\Auth\Events\Login;
use Illuminate\Auth\SessionGuard;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdUser;

/**
 * "Login as user" and back; an impersonation is pinned to the tenant selected when it started.
 */
final class ImpersonationService
{
    private const SESSION_KEY = 'impersonating_from';

    private const TENANT_KEY = 'impersonating_tenant';

    private const TARGET_KEY = 'impersonating_target';

    private const ORIGIN_TENANT_KEY = 'impersonating_origin_tenant';

    private const PASSWORD_KEY = 'impersonating_password';

    private static bool $switching = false;

    /**
     * A missing switch counts as on.
     */
    public static function enabled(): bool
    {
        return (bool) config('noerd.features.impersonation', true);
    }

    /**
     * Whether the impersonator may sign in as the target in the given or the selected tenant.
     *
     * A super admin may do so in any tenant, whatever their own memberships; a tenant admin in the tenants they administer.
     */
    public static function allows(NoerdUser $impersonator, NoerdUser $target, ?int $tenantId = null): bool
    {
        // Never nest: a second hop would strand the original admin in the impersonated account.
        if (! self::enabled() || self::active()) {
            return false;
        }

        $tenantId ??= TenantHelper::getSelectedTenantId();

        if ($tenantId === null || ! ($impersonator->isSuperAdmin() || $impersonator->isAdmin($tenantId))) {
            return false;
        }

        // A super admin is never impersonatable, else attaching one would be a path to a takeover.
        if ($target->isSuperAdmin() || $target->is($impersonator)) {
            return false;
        }

        if ($target->signInRefusal() !== null) {
            return false;
        }

        // The session is pinned to the tenant, so a non-member would land nowhere.
        return $target->tenants()->whereKey($tenantId)->exists();
    }

    /**
     * The tenant to work in as the target: the one named, else the selected one, else (super admin only) the target's first.
     */
    public static function tenantFor(NoerdUser $impersonator, NoerdUser $target, ?int $tenantId = null): ?int
    {
        $tenantId ??= TenantHelper::getSelectedTenantId();

        if ($tenantId !== null && $target->canAccessTenant($tenantId)) {
            return $tenantId;
        }

        if (! $impersonator->isSuperAdmin()) {
            return $tenantId;
        }

        $first = $target->accessibleTenants()->first()?->id;

        return $first === null ? null : (int) $first;
    }

    public static function start(NoerdUser $target, ?int $tenantId = null): void
    {
        $impersonator = NoerdAuth::user();
        $originTenantId = TenantHelper::getSelectedTenantId();

        abort_unless($impersonator instanceof NoerdUser, 403);

        $tenantId = self::tenantFor($impersonator, $target, $tenantId);

        abort_unless(self::allows($impersonator, $target, $tenantId), 403);

        session([
            self::SESSION_KEY => $impersonator->getKey(),
            self::TENANT_KEY => $tenantId,
            self::TARGET_KEY => $target->getKey(),
            self::ORIGIN_TENANT_KEY => $originTenantId,
            self::PASSWORD_KEY => self::passwordHash($impersonator),
        ]);

        self::signIn((int) $target->getKey(), $tenantId);
    }

    public static function stop(): void
    {
        $impersonatorId = self::impersonatorId();
        $tenantId = session(self::ORIGIN_TENANT_KEY) ?? self::pinnedTenantId();
        $tenantId = $tenantId === null ? null : (int) $tenantId;

        $user = NoerdAuth::user();

        // Whoever signed in otherwise never gets the account of the administrator who was here before.
        if ($impersonatorId === null || ! $user instanceof NoerdUser || ! self::isImpersonated($user)) {
            self::forget();
            abort(403);
        }

        $holds = self::holds();
        self::forget();

        // An administrator who may no longer impersonate gets no way back; then the session ends.
        if (! $holds || ! self::signIn($impersonatorId, $tenantId)) {
            NoerdAuth::guard()->logout();
            session()->invalidate();
            session()->regenerateToken();
        }
    }

    public static function active(): bool
    {
        return session()->has(self::SESSION_KEY);
    }

    public static function impersonatorId(): ?int
    {
        $impersonatorId = session(self::SESSION_KEY);

        return $impersonatorId === null ? null : (int) $impersonatorId;
    }

    public static function pinnedTenantId(): ?int
    {
        $tenantId = session(self::TENANT_KEY);

        return $tenantId === null ? null : (int) $tenantId;
    }

    /**
     * Read from the session: the guard still holds the administrator during the switch's Login event.
     */
    public static function isImpersonated(NoerdUser $user): bool
    {
        return self::active() && (int) session(self::TARGET_KEY) === (int) $user->getKey();
    }

    /**
     * Whether the administrator behind the session could still start it: same password, not blocked, still an administrator.
     */
    public static function holds(): bool
    {
        $impersonator = NoerdUser::query()->find(self::impersonatorId());
        $tenantId = self::pinnedTenantId();
        $passwordHash = session(self::PASSWORD_KEY);

        return $impersonator !== null
            && $tenantId !== null
            && is_string($passwordHash)
            && hash_equals($passwordHash, self::passwordHash($impersonator))
            && $impersonator->signInRefusal() === null
            && ($impersonator->isSuperAdmin() || $impersonator->isAdmin($tenantId));
    }

    /**
     * Whether the running sign-in only brings the administrator back to their own account.
     */
    public static function isReturning(): bool
    {
        return self::$switching && ! self::active();
    }

    public static function forget(): void
    {
        session()->forget([self::SESSION_KEY, self::TENANT_KEY, self::TARGET_KEY, self::ORIGIN_TENANT_KEY, self::PASSWORD_KEY]);
    }

    /**
     * Any other sign-in ends the impersonation a session still carries.
     */
    public static function forgetOnLogin(Login $event): void
    {
        if (! self::$switching && $event->guard === NoerdAuth::guardName()) {
            self::forget();
        }
    }

    private static function passwordHash(NoerdUser $user): string
    {
        return hash_hmac('sha256', (string) $user->getAuthPassword(), (string) config('app.key'));
    }

    /**
     * False when no account carries the id; the guard is left untouched then.
     */
    private static function signIn(int $userId, ?int $tenantId): bool
    {
        TenantHelper::clear();
        $guard = NoerdAuth::guard();

        if ($guard instanceof SessionGuard) {
            // The listeners of the sign-in would write to the account left behind.
            $guard->forgetUser();
        }

        self::$switching = true;

        try {
            if ($guard->loginUsingId($userId) === false) {
                return false;
            }
        } finally {
            self::$switching = false;
        }

        $user = NoerdAuth::user();

        // Continue in the pinned tenant, replacing the login listener's own pick.
        if ($tenantId !== null && $user instanceof NoerdUser && $user->canAccessTenant($tenantId)) {
            TenantHelper::setSelectedTenantId($tenantId);
        }

        return true;
    }
}
