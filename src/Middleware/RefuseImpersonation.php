<?php

declare(strict_types=1);

namespace Noerd\Middleware;

use Closure;
use Illuminate\Http\Request;
use Noerd\Services\ImpersonationService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Close a route while an administrator is signed in as another person; lasting access belongs to the person.
 */
final class RefuseImpersonation
{
    public const string ALIAS = 'noerd.no-impersonation';

    public function handle(Request $request, Closure $next): Response
    {
        abort_if($request->hasSession() && ImpersonationService::active(), 403);

        return $next($request);
    }
}
