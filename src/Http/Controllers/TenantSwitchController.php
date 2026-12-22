<?php

declare(strict_types=1);

namespace Noerd\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\RoutePrefix;
use Noerd\Helpers\TenantHelper;
use Noerd\Helpers\TenantStartPage;

/**
 * @internal
 */
final class TenantSwitchController
{
    public function __invoke(Request $request): RedirectResponse
    {
        $tenantId = (int) $request->validate(['tenant' => ['required', 'integer']])['tenant'];

        abort_unless(AccessHelper::canAccessTenant($tenantId), 403);

        TenantHelper::setSelectedTenantId($tenantId);

        // The pages of the tenant left behind must not come back through the back button.
        Inertia::clearHistory();

        return redirect()->to($this->target($request, $tenantId));
    }

    /**
     * Only the path of the client-supplied referer is used, and a record of the old tenant is never reopened.
     */
    private function target(Request $request, int $tenantId): string
    {
        $path = (string) parse_url((string) $request->header('Referer'), PHP_URL_PATH);

        if (mb_trim($path, '/') !== '' && RoutePrefix::owns($path)) {
            return '/' . mb_ltrim($path, '/');
        }

        return TenantStartPage::url($tenantId);
    }
}
