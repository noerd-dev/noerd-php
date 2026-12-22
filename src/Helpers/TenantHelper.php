<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Noerd\Exceptions\MissingTenantContextException;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUserSetting;
use Noerd\Services\ImpersonationService;
use Noerd\Services\RequestStateService;
use Noerd\Services\TenantContextService;

final class TenantHelper
{
    /**
     * The selected-app values of the setup area, the profile area and the apps overview.
     */
    public const SETUP_APP = 'SETUP';

    public const PROFILE_APP = 'PROFILE';

    public const HOME_APP = 'noerd-apps';

    public const SESSION_KEY = 'noerd.selected_tenant_id';

    private const PIN_KEY = 'noerd.selected_tenant_pinned';

    private const SELECTION_BUCKET = 'noerd.selected-tenant';

    /**
     * The tenant of the request: the tenant context, else the signed-in user's selection.
     *
     * Scope and stamp both read it, so a record is never written with another tenant than it is filtered by.
     */
    public static function currentTenantId(): ?int
    {
        return TenantContextService::current() ?? (NoerdAuth::check() ? self::getSelectedTenantId() : null);
    }

    /**
     * @throws MissingTenantContextException
     */
    public static function requireTenantId(): int
    {
        return self::currentTenantId() ?? throw MissingTenantContextException::forTenant();
    }

    /**
     * The selected tenant; never falls back to the first tenant.
     */
    public static function getSelectedTenantId(): ?int
    {
        $user = NoerdAuth::user();

        if ($user === null || self::pinned()) {
            return self::sessionTenantId();
        }

        $memo = &RequestStateService::bucket(self::SELECTION_BUCKET);

        if (! array_key_exists($user->getKey(), $memo)) {
            $id = NoerdUserSetting::query()->where('user_id', $user->getKey())->value('selected_tenant_id');
            $memo[$user->getKey()] = $id ? (int) $id : null;
        }

        return $memo[$user->getKey()];
    }

    /**
     * Pin a tenant to this session without changing the person's selection.
     */
    public static function pin(int $tenantId): void
    {
        session([self::SESSION_KEY => $tenantId, self::PIN_KEY => true]);
        self::clearCache();
    }

    public static function pinned(): bool
    {
        return ImpersonationService::active() || session()->has(self::PIN_KEY);
    }

    /**
     * Select a tenant; an impersonation changes only the session, never the person's stored selection.
     */
    public static function setSelectedTenantId(?int $tenantId): void
    {
        session([self::SESSION_KEY => $tenantId]);

        if (NoerdAuth::check() && ! self::pinned()) {
            NoerdAuth::user()->setting->update(['selected_tenant_id' => $tenantId]);
        }

        self::clearCache();
    }

    public static function getSelectedTenant(): ?NoerdTenant
    {
        $tenantId = self::getSelectedTenantId();

        if (! $tenantId) {
            return null;
        }

        $memo = &RequestStateService::bucket('noerd.tenant');

        if (! array_key_exists($tenantId, $memo)) {
            $memo[$tenantId] = NoerdTenant::find($tenantId);
        }

        return $memo[$tenantId];
    }

    public static function clearCache(): void
    {
        RequestStateService::forget('noerd.tenant');
        RequestStateService::forget(self::SELECTION_BUCKET);
    }

    public static function getSelectedApp(): ?string
    {
        return session('noerd.selected_app');
    }

    public static function setSelectedApp(?string $appName): void
    {
        // The app becomes a path segment of the config lookup, so refuse traversal characters.
        if ($appName !== null && ! preg_match('/^[A-Za-z0-9_-]+$/', $appName)) {
            return;
        }

        session(['noerd.selected_app' => $appName]);
    }

    public static function clear(): void
    {
        session()->forget([
            self::SESSION_KEY,
            self::PIN_KEY,
            'noerd.selected_app',
        ]);
        self::clearCache();
    }

    public static function hasTenant(): bool
    {
        return self::getSelectedTenantId() !== null;
    }

    private static function sessionTenantId(): ?int
    {
        $id = session(self::SESSION_KEY);

        return $id ? (int) $id : null;
    }
}
