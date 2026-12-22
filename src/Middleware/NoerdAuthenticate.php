<?php

declare(strict_types=1);

namespace Noerd\Middleware;

use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Http\Request;
use Noerd\Http\Frame;

/**
 * Sends guests to noerd's own login, never to the host's route('login') of another guard.
 *
 * @internal
 */
final class NoerdAuthenticate extends Authenticate
{
    /**
     * @param  array<int, string>  $guards
     */
    protected function unauthenticated($request, array $guards): never
    {
        // The client decides: a page with input stays and offers to sign in, any other goes to the login.
        abort_if(Frame::active($request) || $request->hasHeader('X-Inertia'), 401);

        parent::unauthenticated($request, $guards);
    }

    protected function redirectTo(Request $request): string
    {
        return route('noerd.login');
    }
}
