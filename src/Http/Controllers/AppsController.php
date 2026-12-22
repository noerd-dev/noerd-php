<?php

declare(strict_types=1);

namespace Noerd\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdApp;
use Noerd\Presenters\ShellPresenter;

/**
 * @internal
 */
final class AppsController
{
    public function index(): Response|RedirectResponse
    {
        $user = NoerdAuth::user();
        $selected = TenantHelper::getSelectedTenantId();

        if (! $selected || ! $user->canAccessTenant($selected)) {
            $first = $user->accessibleTenants()->first()?->id;

            if ($first === null) {
                return redirect()->route('noerd.no-tenant');
            }

            TenantHelper::setSelectedTenantId($first);
        }

        TenantHelper::setSelectedApp(TenantHelper::HOME_APP);

        return Inertia::render('noerd/Apps', [
            'apps' => fn(): array => ShellPresenter::apps(),
        ]);
    }

    /**
     * The target comes from the tenant's own app record, never from the request.
     */
    public function open(string $app): RedirectResponse
    {
        $tenantApp = TenantHelper::getSelectedTenant()?->tenantApps
            ->first(fn(NoerdApp $candidate): bool => mb_strtolower($candidate->name) === mb_strtolower($app));

        abort_unless($tenantApp instanceof NoerdApp, 403);
        abort_if((bool) $tenantApp->pivot->getAttribute('is_hidden'), 403);
        abort_unless((bool) $tenantApp->is_active, 403);
        abort_unless(AccessHelper::canAccessApp($tenantApp->name), 403);
        abort_unless(Route::has((string) $tenantApp->route), 404);

        TenantHelper::setSelectedApp($tenantApp->name);

        return redirect()->route((string) $tenantApp->route);
    }
}
