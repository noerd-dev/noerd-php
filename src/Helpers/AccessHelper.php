<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Noerd\Enums\Profile;
use Noerd\Models\NoerdApp;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Services\RequestStateService;
use Noerd\Services\TenantContextService;

/**
 * Authorization checks: a defined gate decides, otherwise (or while it answers null) the profile baseline of the tenant.
 */
final class AccessHelper
{
    public const APP_GATE = 'noerd.access-app';

    public const OBJECT_READ_GATE = 'noerd.object-read';

    public const OBJECT_WRITE_GATE = 'noerd.object-write';

    public const OBJECT_CREATE_GATE = 'noerd.object-create';

    public const OBJECT_DELETE_GATE = 'noerd.object-delete';

    public const ACTION_GATE = 'noerd.action';

    /**
     * Whether the person (the signed-in one by default) administers the tenant, by default the tenant of the request.
     */
    public static function isAdmin(?NoerdUser $user = null, ?int $tenantId = null): bool
    {
        $user ??= NoerdAuth::user();

        return $user !== null && $user->isAdmin($tenantId);
    }

    public static function isSuperAdmin(?NoerdUser $user = null): bool
    {
        $user ??= NoerdAuth::user();

        return $user !== null && $user->isSuperAdmin();
    }

    /**
     * Whether the person administers at least one tenant: the setup of tenants and accounts, never object access.
     */
    public static function administersAnyTenant(?NoerdUser $user = null): bool
    {
        $user ??= NoerdAuth::user();

        return $user !== null && $user->isAdminOfAnyTenant();
    }

    /**
     * Whether the person may work in the tenant: a membership, also for a super admin.
     */
    public static function canAccessTenant(int $tenantId, ?NoerdUser $user = null): bool
    {
        $user ??= NoerdAuth::user();

        return $user !== null && $user->canAccessTenant($tenantId);
    }

    /**
     * Whether the current user may access the app; the gate always receives the name in uppercase.
     */
    public static function canAccessApp(?string $appName): bool
    {
        $appName = $appName === null ? '' : mb_strtoupper(mb_trim($appName));

        if ($appName === '' || ! self::worksInTenant()) {
            return false;
        }

        return self::decide(self::APP_GATE, $appName, NoerdAuth::user(), null);
    }

    /**
     * Whether one of the apps is assigned to the selected tenant and allowed for the current user.
     */
    public static function canUseApp(string ...$appNames): bool
    {
        $user = NoerdAuth::user();
        $tenantId = TenantHelper::currentTenantId();

        return $user !== null && $tenantId !== null && self::canUseAppAs($user, $tenantId, ...$appNames);
    }

    /**
     * @return list<string> the names in capitals
     */
    public static function assignedApps(int $tenantId): array
    {
        return RequestStateService::remember("apps.{$tenantId}", fn(): array => NoerdTenant::query()->find($tenantId)?->tenantApps
            ->map(fn(NoerdApp $app): string => mb_strtoupper((string) $app->name))
            ->values()
            ->all() ?? []);
    }

    public static function canUseAppAs(NoerdUser $user, int $tenantId, string ...$appNames): bool
    {
        if (! $user->canAccessTenant($tenantId)) {
            return false;
        }

        $assignedNames = array_flip(self::assignedApps($tenantId));

        return TenantContextService::run($tenantId, function () use ($user, $tenantId, $appNames, $assignedNames): bool {
            foreach ($appNames as $appName) {
                $appName = mb_strtoupper(mb_trim($appName));

                if (! isset($assignedNames[$appName])) {
                    continue;
                }

                if (self::decide(self::APP_GATE, $appName, $user, $tenantId)) {
                    return true;
                }
            }

            return false;
        });
    }

    /**
     * @param  class-string|null  $modelClass
     */
    public static function canReadObject(?string $modelClass): bool
    {
        return self::check(self::OBJECT_READ_GATE, $modelClass);
    }

    /**
     * @param  class-string|null  $modelClass
     */
    public static function canWriteObject(?string $modelClass): bool
    {
        return self::check(self::OBJECT_WRITE_GATE, $modelClass);
    }

    /**
     * @param  class-string|null  $modelClass
     */
    public static function canCreateObject(?string $modelClass): bool
    {
        return self::check(self::OBJECT_CREATE_GATE, $modelClass);
    }

    /**
     * @param  class-string|null  $modelClass
     */
    public static function canDeleteObject(?string $modelClass): bool
    {
        return self::check(self::OBJECT_DELETE_GATE, $modelClass);
    }

    /**
     * @param  class-string|null  $modelClass
     */
    public static function canReadObjectAs(NoerdUser $user, int $tenantId, ?string $modelClass): bool
    {
        return self::checkAs($user, $tenantId, self::OBJECT_READ_GATE, $modelClass);
    }

    /**
     * @param  class-string|null  $modelClass
     */
    public static function canWriteObjectAs(NoerdUser $user, int $tenantId, ?string $modelClass): bool
    {
        return self::checkAs($user, $tenantId, self::OBJECT_WRITE_GATE, $modelClass);
    }

    /**
     * @param  class-string|null  $modelClass
     */
    public static function canCreateObjectAs(NoerdUser $user, int $tenantId, ?string $modelClass): bool
    {
        return self::checkAs($user, $tenantId, self::OBJECT_CREATE_GATE, $modelClass);
    }

    /**
     * @param  class-string|null  $modelClass
     */
    public static function canDeleteObjectAs(NoerdUser $user, int $tenantId, ?string $modelClass): bool
    {
        return self::checkAs($user, $tenantId, self::OBJECT_DELETE_GATE, $modelClass);
    }

    public static function canPerformActionAs(NoerdUser $user, int $tenantId, ?string $actionKey): bool
    {
        if ($actionKey === null || $actionKey === '') {
            return true;
        }

        return self::checkAs($user, $tenantId, self::ACTION_GATE, $actionKey);
    }

    /**
     * A defined gate is checked as such, any other ability against the tenant policy.
     */
    public static function canPassGate(string $ability): bool
    {
        $user = NoerdAuth::user();

        if ($user === null) {
            return false;
        }

        return Gate::has($ability) ? $user->can($ability) : $user->can($ability, NoerdTenant::class);
    }

    /**
     * Whether the current user may run a named action; no action key asks for nothing.
     */
    public static function canPerformAction(?string $actionKey): bool
    {
        if ($actionKey === null || $actionKey === '') {
            return true;
        }

        if (! self::worksInTenant()) {
            return false;
        }

        return self::decide(self::ACTION_GATE, $actionKey, NoerdAuth::user(), null);
    }

    /**
     * Whether the signed-in person may work in the tenant of the call.
     */
    private static function worksInTenant(): bool
    {
        $tenantId = TenantHelper::currentTenantId();

        return $tenantId !== null && self::canAccessTenant($tenantId);
    }

    private static function check(string $gate, ?string $modelClass): bool
    {
        if ($modelClass === null || ! self::worksInTenant()) {
            return false;
        }

        return self::decide($gate, $modelClass, NoerdAuth::user(), null);
    }

    private static function checkAs(NoerdUser $user, int $tenantId, string $gate, ?string $modelClass): bool
    {
        if (! $user->canAccessTenant($tenantId)) {
            return false;
        }

        if ($modelClass === null) {
            return false;
        }

        return TenantContextService::run($tenantId, fn(): bool => self::decide($gate, $modelClass, $user, $tenantId));
    }

    /**
     * A gate answering null has no opinion, so the profile baseline decides as if it were not defined.
     */
    private static function decide(string $gate, string $argument, ?NoerdUser $user, ?int $tenantId): bool
    {
        if (! Gate::has($gate)) {
            return self::profileBaselineAllows($user, $tenantId);
        }

        $result = Gate::forUser($user)->raw($gate, [$argument]);

        if ($result === null) {
            return self::profileBaselineAllows($user, $tenantId);
        }

        if ($result instanceof Response) {
            return $result->allowed();
        }

        return (bool) $result;
    }

    /**
     * A member without a profile behaves like User; a module's profile allows nothing without its gates.
     */
    private static function profileBaselineAllows(?NoerdUser $user = null, ?int $tenantId = null): bool
    {
        $user ??= NoerdAuth::user();

        if ($user === null) {
            return false;
        }

        if ($user->isAdmin($tenantId)) {
            return true;
        }

        $key = $user->currentProfileKey($tenantId);

        if ($key === null) {
            return true;
        }

        if (Profile::tryFrom($key) === null) {
            $warned = &RequestStateService::bucket('noerd.unknown-profiles');

            if (! isset($warned[$key])) {
                $warned[$key] = true;
                Log::warning(sprintf('The profile [%s] is no built-in profile and no gate gives it a meaning: nothing is allowed.', $key));
            }

            return false;
        }

        return true;
    }
}
