<?php

declare(strict_types=1);

namespace Noerd\Http\Controllers\Auth;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Noerd\Helpers\NoerdAuth;
use Noerd\Services\ImpersonationService;

/**
 * @internal
 */
final class LogoutController
{
    public function __invoke(Request $request): RedirectResponse
    {
        NoerdAuth::guard()->logout();

        // Never invalidate the whole session: a host guard may share the session cookie.
        $request->session()->forget(['noerd', 'url.intended']);
        ImpersonationService::forget();
        $request->session()->regenerate(true);
        $request->session()->regenerateToken();

        // The pages this person saw must not come back through the back button.
        Inertia::clearHistory();

        return redirect()->route('noerd.login');
    }
}
