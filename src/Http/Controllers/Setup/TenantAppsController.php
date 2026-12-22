<?php

declare(strict_types=1);

namespace Noerd\Http\Controllers\Setup;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdApp;
use Noerd\Models\NoerdTenant;

/**
 * Setup → Apps: the administrator orders and hides the tenant's apps; which apps it has is decided elsewhere.
 *
 * @internal
 */
final class TenantAppsController extends SetupController
{
    public function show(): Response
    {
        return Inertia::render('noerd/setup/TenantApps', [
            'assigned' => $this->tenant()->tenantApps()->get()
                ->map(fn(NoerdApp $app): array => [...self::entry($app), 'hidden' => (bool) $app->pivot->getAttribute('is_hidden')])
                ->values()->all(),
            'urls' => [
                'hidden' => route('noerd.tenant-apps.hidden', absolute: false),
                'order' => route('noerd.tenant-apps.order', absolute: false),
            ],
        ]);
    }

    public function hidden(Request $request): JsonResponse|RedirectResponse
    {
        $tenant = $this->tenant();
        $app = $tenant->tenantApps()->whereKey((int) $request->input('app'))->first();
        abort_if($app === null, 404);

        $tenant->tenantApps()->updateExistingPivot($app->id, ['is_hidden' => ! $app->pivot->getAttribute('is_hidden')]);

        return $this->done($request, null);
    }

    /**
     * The order of the app bar; an app the tenant does not have is ignored, a missing one keeps its place behind.
     */
    public function order(Request $request): JsonResponse|RedirectResponse
    {
        $tenant = $this->tenant();
        $current = $tenant->tenantApps()->pluck('noerd_apps.id')->map(fn(mixed $id): int => (int) $id)->all();
        $wanted = array_values(array_unique(array_map('intval', array_filter((array) $request->input('apps', []), 'is_numeric'))));
        $order = [...array_values(array_intersect($wanted, $current)), ...array_values(array_diff($current, $wanted))];

        DB::transaction(function () use ($tenant, $order): void {
            foreach ($order as $position => $appId) {
                $tenant->tenantApps()->updateExistingPivot($appId, ['sort_order' => $position]);
            }
        });

        return $this->done($request, null);
    }

    /**
     * @return array{id: int, title: string, icon: ?string, name: string}
     */
    private static function entry(NoerdApp $app): array
    {
        return [
            'id' => (int) $app->id,
            'title' => __((string) $app->title),
            'icon' => $app->icon,
            'name' => (string) $app->name,
        ];
    }

    private function tenant(): NoerdTenant
    {
        return NoerdTenant::findOrFail(TenantHelper::getSelectedTenantId());
    }
}
