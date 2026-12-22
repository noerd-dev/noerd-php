<?php

declare(strict_types=1);

namespace Noerd\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds the headers of `noerd.security_headers` that the response does not set itself.
 *
 * @internal
 */
final class SetSecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        foreach ((array) config('noerd.security_headers', []) as $name => $value) {
            if (! is_string($name) || ! is_string($value) || $value === '' || $response->headers->has($name)) {
                continue;
            }

            $response->headers->set($name, $value);
        }

        return $response;
    }
}
