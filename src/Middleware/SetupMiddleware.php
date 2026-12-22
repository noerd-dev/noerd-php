<?php

declare(strict_types=1);

namespace Noerd\Middleware;

use Closure;
use Illuminate\Http\Request;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\SelectedApp;
use Noerd\Helpers\TenantHelper;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
final class SetupMiddleware
{
    /**
     * @param Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response) $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = NoerdAuth::user();

        if (! $user) {
            return redirect()->route('noerd.login');
        }

        if (! TenantHelper::getSelectedTenantId()) {
            $firstTenantId = $user->accessibleTenants()->first()?->id;

            if (! $firstTenantId) {
                return redirect()->route('noerd.no-tenant');
            }

            TenantHelper::setSelectedTenantId($firstTenantId);
        }

        // Authorize before the switch, so a denied user is not left in the setup app.
        if (! AccessHelper::isAdmin($user) && ! AccessHelper::isSuperAdmin($user)) {
            abort(403);
        }

        $tenant = TenantHelper::getSelectedTenant();

        if ($tenant === null || ! SelectedApp::staysOn($request, $tenant)) {
            TenantHelper::setSelectedApp(TenantHelper::SETUP_APP);
        }

        return $next($request);
    }
}
