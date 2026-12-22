<?php

declare(strict_types=1);

namespace Noerd\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\RelativePath;
use Noerd\Helpers\TenantHelper;
use Noerd\Http\FrameAnswer;

/**
 * Switch to a tenant of the person, then open a page of the own host there: the one way to something of another tenant.
 *
 * @internal
 */
final class TenantSwitchAndOpenController
{
    public function __invoke(Request $request): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'tenant' => ['required', 'integer'],
            'path' => ['nullable', 'string', 'max:2048'],
        ]);
        $tenantId = (int) $data['tenant'];
        $path = $data['path'] ?? null;

        abort_unless(AccessHelper::canAccessTenant($tenantId), 403);

        if ($path !== null && ! RelativePath::isSafe($path)) {
            throw ValidationException::withMessages(['path' => __('The page you are looking for does not exist.')]);
        }

        TenantHelper::setSelectedTenantId($tenantId);

        // The pages of the tenant left behind must not come back through the back button.
        Inertia::clearHistory();

        return FrameAnswer::make(redirect: $path ?? route('noerd.apps', absolute: false), close: true)->respond($request);
    }
}
