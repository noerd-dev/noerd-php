<?php

declare(strict_types=1);

namespace Noerd\Middleware;

use Closure;
use Illuminate\Http\Request;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\TenantHelper;
use Symfony\Component\HttpFoundation\Response;

/**
 * Re-check the session's tenant on every request, so revoked access takes effect at once.
 *
 * @internal
 */
final class EnsureTenantMembership
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = NoerdAuth::user();
        $selectedTenantId = TenantHelper::getSelectedTenantId();

        if ($user && $selectedTenantId && ! $user->canAccessTenant($selectedTenantId)) {
            TenantHelper::setSelectedTenantId($user->accessibleTenants()->first()?->id);
            TenantHelper::setSelectedApp(null);
        }

        return $next($request);
    }
}
