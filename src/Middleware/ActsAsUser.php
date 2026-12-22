<?php

declare(strict_types=1);

namespace Noerd\Middleware;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Noerd\Data\ActingUser;
use Noerd\Helpers\NoerdAuth;
use Noerd\Models\NoerdUser;
use Noerd\Services\TenantContextService;
use Symfony\Component\HttpFoundation\Response;

/**
 * A request of a token acts as a person in a tenant: the guard user, the tenant context and the language, restored afterwards.
 * A subclass checks its own token and answers its own refusals.
 */
abstract class ActsAsUser
{
    /**
     * Who the request acts as, or the answer that refuses it.
     */
    abstract protected function resolve(Request $request): ActingUser|Response;
    /**
     * @param  Closure(Request): Response  $next
     */
    final public function handle(Request $request, Closure $next): Response
    {
        $acting = $this->resolve($request);

        if ($acting instanceof Response) {
            return $acting;
        }

        $guard = NoerdAuth::guard();
        $previousUser = $guard->hasUser() ? $guard->user() : null;
        $previousTenantId = TenantContextService::current();
        $previousLocale = App::getLocale();

        if ($acting->user !== null) {
            $guard->setUser($acting->user);
        }

        if ($acting->tenantId !== null) {
            TenantContextService::set($acting->tenantId);
        }

        if ($acting->locale !== null && $acting->locale !== '') {
            App::setLocale($acting->locale);
        }

        try {
            return $next($request);
        } finally {
            TenantContextService::set($previousTenantId);
            App::setLocale($previousLocale);

            if ($acting->user !== null) {
                $previousUser !== null ? $guard->setUser($previousUser) : (method_exists($guard, 'forgetUser') ? $guard->forgetUser() : null);
            }
        }
    }

    /**
     * The noerd user behind an authenticated account, read fresh; null for another account or one that may not sign in.
     */
    final protected static function signedInUser(?Authenticatable $account): ?NoerdUser
    {
        if ($account === null) {
            return null;
        }

        $user = $account instanceof NoerdUser && $account->exists ? NoerdUser::query()->find($account->getAuthIdentifier()) : null;

        return $user instanceof NoerdUser && $user->signInRefusal() === null ? $user : null;
    }
}
