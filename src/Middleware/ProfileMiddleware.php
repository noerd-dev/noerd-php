<?php

declare(strict_types=1);

namespace Noerd\Middleware;

use Closure;
use Illuminate\Http\Request;
use Noerd\Helpers\TenantHelper;
use Symfony\Component\HttpFoundation\Response;

/**
 * Select the profile navigation; open to every signed-in person.
 *
 * @internal
 */
final class ProfileMiddleware
{
    public const string APP = TenantHelper::PROFILE_APP;

    public function handle(Request $request, Closure $next): Response
    {
        TenantHelper::setSelectedApp(self::APP);

        return $next($request);
    }
}
