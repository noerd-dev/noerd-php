<?php

declare(strict_types=1);

namespace Noerd\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdLanguage;
use Symfony\Component\HttpFoundation\Response;

final class SetUserLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        // The noerd guard only, never a host guard's user.
        $user = NoerdAuth::user();

        if ($user && $user->locale) {
            App::setLocale($this->offered((string) $user->locale));
        }

        return $next($request);
    }

    /**
     * A language switched off for the tenant is gone for everybody, also for those who had chosen it.
     */
    private function offered(string $locale): string
    {
        $codes = TenantHelper::currentTenantId() === null ? [] : NoerdLanguage::activeCodes();

        return $codes === [] || in_array($locale, $codes, true) ? $locale : $codes[0];
    }
}
