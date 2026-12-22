<?php

declare(strict_types=1);

namespace Noerd\Middleware;

use Closure;
use Illuminate\Http\Request;
use Noerd\Data\Screen;
use Noerd\Data\ScreenAccess;
use Noerd\Enums\NoerdExceptionType;
use Noerd\Enums\ScreenAccessVerdict;
use Noerd\Exceptions\NoerdException;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\SelectedApp;
use Noerd\Helpers\TenantHelper;
use Noerd\Services\ScreenAccessService;
use Symfony\Component\HttpFoundation\Response;

/**
 * The gate of every page `Route::noerd()` registers; it also selects the app the navigation shows.
 *
 * @internal
 */
final class ScreenAccessMiddleware
{
    public const ALIAS = 'noerd.screen';

    public function __construct(private readonly ScreenAccessService $screenAccessService) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = NoerdAuth::user();

        if (! $user) {
            return redirect()->route('noerd.login');
        }

        $tenant = TenantHelper::getSelectedTenant();

        if (! $tenant) {
            return redirect()->route('noerd.no-tenant');
        }

        $screen = Screen::fromRoute($request->route());

        if ($screen === null) {
            return $next($request);
        }

        $rules = $this->screenAccessService->rulesOf($screen);
        $verdict = $this->screenAccessService->verdictOfAll($rules, $user, $tenant->id);
        $apps = array_merge(...array_map(fn(?ScreenAccess $rule): array => $rule === null ? [] : $rule->apps, $rules));

        match ($verdict) {
            ScreenAccessVerdict::Allowed => null,
            ScreenAccessVerdict::AppNotAssigned => throw new NoerdException(NoerdExceptionType::AppNotAssigned, appName: $apps[0] ?? null),
            ScreenAccessVerdict::AppAccessDenied => throw new NoerdException(NoerdExceptionType::AppAccessDenied, appName: $apps[0] ?? null),
            ScreenAccessVerdict::Missing => abort($this->screenAccessService->hasYaml($screen) ? 403 : 404),
            default => abort(403),
        };

        abort_unless($screen->ofResource() || $this->screenAccessService->opensOnScreen($screen), 404);

        if (array_any($rules, fn(?ScreenAccess $rule): bool => $rule?->profile === true)) {
            TenantHelper::setSelectedApp(TenantHelper::PROFILE_APP);
        } elseif ($apps !== []) {
            SelectedApp::selectFor($request, $tenant, $apps);
        } elseif (($this->screenAccessService->ownerAppOf($screen) === 'setup' || self::administers($rules)) && ! SelectedApp::staysOn($request, $tenant)) {
            TenantHelper::setSelectedApp(TenantHelper::SETUP_APP);
        }

        return $next($request);
    }

    /**
     * A screen of `access: admin` without an app belongs to the setup.
     *
     * @param  list<ScreenAccess|null>  $rules
     */
    private static function administers(array $rules): bool
    {
        $rules = array_values(array_filter($rules));

        return $rules !== [] && array_all($rules, fn(ScreenAccess $rule): bool => $rule->admin && $rule->apps === []);
    }
}
