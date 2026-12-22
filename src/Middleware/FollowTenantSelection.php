<?php

declare(strict_types=1);

namespace Noerd\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Noerd\Helpers\TenantHelper;
use Noerd\Helpers\TenantStartPage;
use Noerd\Http\Frame;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reloads a page, or refuses a write, rendered for a tenant the person has switched away from since.
 */
final class FollowTenantSelection
{
    public const string HEADER = 'X-Noerd-Tenant';

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $sent = $request->headers->get(self::HEADER);
        $current = TenantHelper::currentTenantId();

        if ($sent === null || $sent === '' || $current === null || (int) $sent === $current) {
            return $next($request);
        }

        $visit = $request->header('X-Inertia') !== null;

        if (! $visit && $request->isMethodSafe()) {
            return $next($request);
        }

        $company = (string) TenantHelper::getSelectedTenant()?->name;
        $location = TenantStartPage::url($current);
        $message = $request->isMethodSafe()
            ? __('You now work in :company.', ['company' => $company])
            : __('You switched to :company in the meantime — nothing was saved.', ['company' => $company]);

        // Following a switch is news, not a failure; a refused write is one.
        Inertia::flash($request->isMethodSafe() ? 'message' : 'error', $message);

        if ($visit || (! $request->expectsJson() && ! Frame::active($request))) {
            return Inertia::location($location);
        }

        return new JsonResponse(['message' => $message, 'conflict' => true, 'location' => $location], Response::HTTP_CONFLICT);
    }
}
