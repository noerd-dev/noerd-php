<?php

declare(strict_types=1);

namespace Noerd\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession;
use Noerd\Models\NoerdUser;
use Noerd\Services\ImpersonationService;

/**
 * Signs out every other session of an account once its password changes; tokens stay valid.
 *
 * A session whose user changed without a sign-in takes the new user's hash instead of being signed out;
 * an impersonation ends with the password or the rights of the administrator behind it.
 */
final class NoerdAuthenticateSession extends AuthenticateSession
{
    public const ACCOUNT_KEY = 'noerd_password_hash_account';

    public function handle($request, Closure $next)
    {
        $account = $request->user()?->getAuthIdentifier();

        if ($account !== null && $request->hasSession() && $request->session()->get(self::ACCOUNT_KEY) !== $account) {
            $request->session()->forget('password_hash_' . $this->auth->getDefaultDriver());
        }

        if ($request->hasSession() && $request->user() instanceof NoerdUser && ImpersonationService::isImpersonated($request->user()) && ! ImpersonationService::holds()) {
            $this->logout($request);
        }

        return parent::handle($request, $next);
    }

    protected function storePasswordHashInSession($request): void
    {
        parent::storePasswordHashInSession($request);

        $request->session()->put(self::ACCOUNT_KEY, $request->user()?->getAuthIdentifier());
    }

    protected function redirectTo(Request $request): string
    {
        return route('noerd.login');
    }
}
