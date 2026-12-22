<?php

declare(strict_types=1);

namespace Noerd\Http\Controllers\Profile;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Noerd\Helpers\NoerdAuth;
use Noerd\Services\ImpersonationService;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * @internal
 */
final class ProfileDeleteController
{
    public function show(): Response
    {
        return Inertia::render('noerd/profile/Delete', [
            'loginName' => $this->confirmsPassword() ? null : NoerdAuth::user()->loginName(),
            'urls' => ['destroy' => route('noerd.profile.account.destroy', absolute: false)],
        ]);
    }

    public function destroy(Request $request): HttpResponse
    {
        $user = NoerdAuth::user();
        $field = $this->confirmsPassword() ? 'password' : 'login_name';

        $request->validate([$field => ['required', 'string']], attributes: ['password' => __('Password'), 'login_name' => __('Sign-in name')]);

        if ($field === 'password' && ! Hash::check((string) $request->input('password'), (string) $user->password)) {
            throw ValidationException::withMessages(['password' => __('This password does not match our records.')]);
        }

        if ($field === 'login_name' && mb_strtolower(mb_trim((string) $request->input('login_name'))) !== mb_strtolower($user->loginName())) {
            throw ValidationException::withMessages(['login_name' => __('This is not the name you sign in with.')]);
        }

        // An impersonation sees one tenant only, so the check below would miss the others.
        if (ImpersonationService::active()) {
            throw ValidationException::withMessages([$field => __('Only the person themselves can delete this account.')]);
        }

        foreach ($user->adminTenants as $tenant) {
            if ($tenant->isLastAdmin($user)) {
                throw ValidationException::withMessages([
                    $field => __('You are the only administrator of :tenant. Assign another administrator first.', ['tenant' => $tenant->name]),
                ]);
            }
        }

        NoerdAuth::guard()->logout();

        // Every membership ends through the tenant, so the modules hear it.
        foreach ($user->tenants()->get() as $tenant) {
            $tenant->removeMember($user);
        }

        $user->userSetting()->delete();
        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // A full page load, so the back button cannot bring back the pages of this person.
        Inertia::clearHistory();

        return Inertia::location('/');
    }

    /**
     * A person signed in by another module may have no password to ask for.
     */
    private function confirmsPassword(): bool
    {
        return NoerdAuth::passwordLoginEnabled() && (string) NoerdAuth::user()->getAuthPassword() !== '';
    }
}
