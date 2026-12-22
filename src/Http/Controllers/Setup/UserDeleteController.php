<?php

declare(strict_types=1);

namespace Noerd\Http\Controllers\Setup;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\Tenancy;
use Noerd\Models\NoerdUser;
use Noerd\Services\NoerdUserAdministrationService;

/**
 * Deletes an account for good: only a super admin, never their own account, never a super admin.
 *
 * @internal
 */
final class UserDeleteController extends SetupController
{
    public function show(string $modelId): Response
    {
        $user = $this->target($modelId);

        return Inertia::render('noerd/setup/UserDelete', [
            'user' => [
                'name' => (string) $user->name,
                'loginName' => $user->loginName(),
                'loginLabel' => NoerdAuth::usernameLoginEnabled() ? __('Username') : __('Email'),
            ],
            /* A project with one tenant names none: the account simply loses its access. */
            'tenants' => Tenancy::multiple() ? $user->tenants()->orderBy('name')->pluck('name')->all() : null,
            'urls' => ['destroy' => route('noerd.users.account.destroy', ['modelId' => $user->id], false)],
        ]);
    }

    public function destroy(Request $request, string $modelId): JsonResponse|RedirectResponse
    {
        app(NoerdUserAdministrationService::class)->deleteAccount($this->admin(), $this->target($modelId));

        return $this->done($request, __('Account deleted'), route('noerd.users.index', absolute: false), close: true);
    }

    private function target(string $modelId): NoerdUser
    {
        $noerdUserAdministrationService = app(NoerdUserAdministrationService::class);
        $admin = $this->admin();
        $user = $noerdUserAdministrationService->authorizeTarget($admin, $modelId);

        abort_unless($noerdUserAdministrationService->canDeleteAccount($admin, $user), 403);

        return $user;
    }
}
