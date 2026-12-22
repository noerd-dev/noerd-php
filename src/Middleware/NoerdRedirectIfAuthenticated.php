<?php

declare(strict_types=1);

namespace Noerd\Middleware;

use Illuminate\Auth\Middleware\RedirectIfAuthenticated;
use Illuminate\Http\Request;

/**
 * Sends a signed-in noerd user to the apps dashboard, never to a starter kit's redirect.
 *
 * @internal
 */
final class NoerdRedirectIfAuthenticated extends RedirectIfAuthenticated
{
    protected function redirectTo(Request $request): string
    {
        return route('noerd.apps', absolute: false);
    }
}
