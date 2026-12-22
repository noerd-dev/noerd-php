<?php

declare(strict_types=1);

namespace Noerd\Resources\Api;

use Closure;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Noerd\Resources\ResourceChannelLimits;
use Symfony\Component\HttpFoundation\Response;

/**
 * Limits the requests of one address before the token is read; Laravel would sort its own throttle behind the sign-in.
 */
final class ThrottleAddress
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! ResourceChannelLimits::attemptFrom((string) $request->ip())) {
            throw new ThrottleRequestsException(__('Too many requests. Wait a minute and try again.'));
        }

        return $next($request);
    }
}
