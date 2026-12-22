<?php

declare(strict_types=1);

namespace Noerd\Http\Controllers\Setup;

use Illuminate\Http\RedirectResponse;
use Noerd\Services\ImpersonationService;

/**
 * Ends "Login as user"; the route sits outside the setup area because the impersonated person is rarely an administrator.
 *
 * @internal
 */
final class ImpersonationController
{
    public function stop(): RedirectResponse
    {
        ImpersonationService::stop();

        return redirect()->route('noerd.apps');
    }
}
