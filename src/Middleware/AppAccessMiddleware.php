<?php

declare(strict_types=1);

namespace Noerd\Middleware;

use Closure;
use Illuminate\Http\Request;
use Noerd\Enums\NoerdExceptionType;
use Noerd\Exceptions\NoerdException;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\SelectedApp;
use Noerd\Helpers\TenantHelper;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards the routes of one or more tenant apps; one usable app suffices and becomes the selected app.
 *
 * @internal
 */
final class AppAccessMiddleware
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string ...$appNames): Response
    {
        $user = NoerdAuth::user();

        if (! $user) {
            return redirect()->route('noerd.login');
        }

        $tenant = TenantHelper::getSelectedTenant();

        if (! $tenant) {
            return redirect()->route('noerd.no-tenant');
        }

        $appNames = array_values(array_filter(array_map(
            fn(string $name): string => mb_strtolower(mb_trim($name)),
            $appNames,
        )));

        $assignedRows = $tenant->tenantApps()->namedAny($appNames)->get();
        $assignedNames = $assignedRows->pluck('name')->map(fn(string $name): string => mb_strtolower($name))->all();

        $assigned = array_values(array_filter(
            $appNames,
            fn(string $candidate): bool => in_array($candidate, $assignedNames, true),
        ));

        if ($assigned === []) {
            throw new NoerdException(
                NoerdExceptionType::AppNotAssigned,
                appName: mb_strtoupper($appNames[0] ?? ''),
            );
        }

        $accessible = array_values(array_filter(
            $assigned,
            fn(string $candidate): bool => AccessHelper::canAccessApp($candidate),
        ));

        if ($accessible === []) {
            throw new NoerdException(
                NoerdExceptionType::AppAccessDenied,
                appName: mb_strtoupper($assigned[0]),
            );
        }

        SelectedApp::selectFor($request, $tenant, $accessible);

        return $next($request);
    }
}
