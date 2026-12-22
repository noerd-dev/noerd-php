<?php

declare(strict_types=1);

namespace Noerd\Resources\Api;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses in JSON whatever the client accepts: a redirect to a login page is no answer of an API.
 */
final class AnswerJson
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->headers->set('Accept', 'application/json');

        return $next($request);
    }
}
