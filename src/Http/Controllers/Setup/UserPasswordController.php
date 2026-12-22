<?php

declare(strict_types=1);

namespace Noerd\Http\Controllers\Setup;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;
use Noerd\Helpers\NoerdAuth;
use Noerd\Models\NoerdUser;
use Noerd\Services\NoerdUserAdministrationService;

/**
 * Sets the password of another person's account, as a super admin.
 *
 * @internal
 */
final class UserPasswordController extends SetupController
{
    public function show(string $modelId): Response
    {
        $user = $this->target($modelId);

        return Inertia::render('noerd/setup/UserPassword', [
            // The sign-in name is a username while the installation signs in by username.
            'user' => ['name' => (string) $user->name, 'loginName' => $user->loginName(), 'loginLabel' => NoerdAuth::usernameLoginEnabled() ? __('Username') : __('Email')],
            // Only a suggestion: nothing is stored until they save.
            'suggestion' => Inertia::optional(fn(): string => Str::password(16)),
            'urls' => ['save' => route('noerd.users.password.update', ['modelId' => $user->id], false)],
        ]);
    }

    public function update(Request $request, string $modelId): JsonResponse|RedirectResponse
    {
        $user = $this->target($modelId);

        $validated = $request->validate([
            'password' => ['required', 'string', 'confirmed', Password::defaults()],
        ], [], ['password' => __('Password')]);

        app(NoerdUserAdministrationService::class)->setPassword($this->admin(), $user, $validated['password']);

        return $this->done($request, __('Password saved'), close: true);
    }

    /**
     * Authorized on every request: the target account first, then the right to set its password.
     */
    private function target(string $modelId): NoerdUser
    {
        $noerdUserAdministrationService = app(NoerdUserAdministrationService::class);
        $admin = $this->admin();
        $user = $noerdUserAdministrationService->authorizeTarget($admin, $modelId);

        abort_unless($noerdUserAdministrationService->canSetPassword($admin, $user), 403);

        return $user;
    }
}
