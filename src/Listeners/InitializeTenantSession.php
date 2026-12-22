<?php

declare(strict_types=1);

namespace Noerd\Listeners;

use Illuminate\Auth\Events\Authenticated;
use Illuminate\Auth\Events\Login;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdUser;
use Noerd\Services\TenantContextService;

/**
 * A selected tenant the authenticated person may no longer use, or none, becomes their first accessible tenant.
 */
class InitializeTenantSession
{
    public function handle(Login|Authenticated $event): void
    {
        if ($event->guard !== NoerdAuth::guardName()) {
            return;
        }

        $user = $event->user;

        // A host may point another provider at the same guard.
        if (! $user instanceof NoerdUser) {
            return;
        }

        // A token API, an impersonation or an app's web view keeps its tenant.
        if (TenantContextService::current() !== null || TenantHelper::pinned()) {
            return;
        }

        $selectedTenantId = TenantHelper::getSelectedTenantId();

        if ($selectedTenantId !== null && $user->canAccessTenant($selectedTenantId)) {
            return;
        }

        $firstTenantId = $user->accessibleTenants()->first()?->id;

        if ($firstTenantId !== $selectedTenantId) {
            TenantHelper::setSelectedTenantId($firstTenantId);
        }
    }
}
