<?php

declare(strict_types=1);

namespace Noerd\Http\Controllers\Profile;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Noerd\Helpers\NoerdAuth;
use Noerd\Models\NoerdUser;
use Noerd\Notifications\ConfirmEmailAddressNotification;
use Noerd\Rules\FreeAsUsername;
use Noerd\Services\ImpersonationService;
use Noerd\Services\NoerdUserAccountService;

/**
 * Profile area: the person's name, e-mail address and password.
 *
 * @internal
 */
final class ProfileController
{
    private const string LOCKED_ADDRESS = 'You sign in with this email address at another service. Only a super admin can change it here.';

    public function show(): Response
    {
        $user = NoerdAuth::user();

        return Inertia::render('noerd/profile/Account', [
            'profile' => [
                'name' => (string) ($user->name ?? $user->loginName()),
                'email' => (string) $user->email,
                'username' => NoerdAuth::usernameLoginEnabled() ? $user->username : null,
                'emailRequired' => ! NoerdAuth::usernameLoginEnabled(),
            ],
            'passwordLogin' => NoerdAuth::passwordLoginEnabled(),
            'emailLocked' => NoerdAuth::passwordLoginEnabled() ? null : __(self::LOCKED_ADDRESS),
            'pendingAddress' => session('pending_address'),
            'urls' => [
                'update' => route('noerd.profile.update', absolute: false),
                'password' => route('noerd.profile.password.update', absolute: false),
            ],
        ]);
    }

    public function update(Request $request, NoerdUserAccountService $noerdUserAccountService): RedirectResponse
    {
        $user = NoerdAuth::user();
        $address = mb_trim((string) $request->input('email'));
        $changesAddress = mb_strtolower($address) !== mb_strtolower((string) $user->email);
        $confirmsAddress = $changesAddress && (string) $user->getAuthPassword() !== '';

        if ($changesAddress && ! NoerdAuth::passwordLoginEnabled()) {
            throw ValidationException::withMessages(['email' => __(self::LOCKED_ADDRESS)]);
        }

        // Without a password to ask for, nothing proves that the person agrees.
        if ($changesAddress && ! $confirmsAddress && ImpersonationService::active()) {
            throw ValidationException::withMessages(['email' => __('Only the person themselves can change this address.')]);
        }

        $attempts = 'noerd-profile-address|' . $user->id;

        if ($confirmsAddress) {
            $this->ensureAttemptsLeft($attempts, 'current_password');
        }

        $validator = validator($request->all(), [
            'name' => ['required', 'string', 'max:255'],
            'current_password' => $confirmsAddress ? ['required', 'string', 'current_password:' . NoerdAuth::guardName()] : ['exclude'],
            'email' => $changesAddress ? $this->addressRules($user) : ['exclude'],
        ], attributes: ['name' => __('Name'), 'current_password' => __('Current Password'), 'email' => __('Email')]);

        if ($confirmsAddress && $request->filled('current_password') && $validator->errors()->has('current_password')) {
            RateLimiter::hit($attempts);
        }

        $validated = $validator->validate();
        $links = 'noerd-profile-address-link|' . $user->id;

        if ($changesAddress && $address !== '') {
            $this->ensureAttemptsLeft($links, 'email');
        }

        $user->fill(['name' => $validated['name'], ...($changesAddress && $address === '' ? ['email' => null] : [])]);
        $noerdUserAccountService->saveAccount($user);

        if (! $changesAddress || $address === '') {
            Inertia::flash('message', __('Saved'));

            return back();
        }

        RateLimiter::hit($links, 3600);
        Notification::route('mail', $validated['email'])
            ->notify((new ConfirmEmailAddressNotification($user, $validated['email']))->locale($user->preferredLocale()));

        return back()->with('pending_address', $validated['email']);
    }

    /**
     * Only the account that asked may open the link, so a click of the address's true owner gives nothing away.
     */
    public function confirmAddress(Request $request, NoerdUserAccountService $noerdUserAccountService): RedirectResponse
    {
        $user = NoerdAuth::user();
        abort_unless((string) $user->getKey() === (string) $request->query('account'), 403);

        $address = (string) $request->query('address');
        $valid = NoerdAuth::passwordLoginEnabled()
            && hash_equals(ConfirmEmailAddressNotification::fingerprint($user), (string) $request->query('replaces'))
            && validator(['email' => $address], ['email' => $this->addressRules($user)])->passes();

        if ($valid) {
            $user->email = $address;
            $noerdUserAccountService->saveAccount($user, addressVerified: true);
        }

        Inertia::flash($valid ? 'message' : 'error', $valid ? __('Your email address was changed') : __('This link is no longer valid.'));

        return redirect()->route('noerd.profile');
    }

    public function password(Request $request): RedirectResponse
    {
        abort_unless(NoerdAuth::passwordLoginEnabled(), 404);

        $validated = $request->validate([
            // Pin the guard: unqualified the rule checks the application default, which is not noerd's guard.
            'current_password' => ['required', 'string', 'current_password:' . NoerdAuth::guardName()],
            'password' => ['required', 'string', Password::defaults(), 'confirmed'],
        ], attributes: ['current_password' => __('Current Password'), 'password' => __('New Password')]);

        NoerdAuth::user()->update(['password' => Hash::make($validated['password'])]);

        Inertia::flash('message', __('Saved'));

        return back();
    }

    /**
     * @return list<mixed>
     */
    private function addressRules(NoerdUser $user): array
    {
        return [
            NoerdAuth::usernameLoginEnabled() ? 'nullable' : 'required',
            'string',
            'lowercase',
            'email',
            'max:255',
            Rule::unique(NoerdUser::class)->ignore($user->id),
            ...(NoerdAuth::usernameLoginEnabled() ? [] : [new FreeAsUsername($user)]),
        ];
    }

    /**
     * @throws ValidationException
     */
    private function ensureAttemptsLeft(string $key, string $field): void
    {
        if (! RateLimiter::tooManyAttempts($key, 5)) {
            return;
        }

        $seconds = RateLimiter::availableIn($key);

        throw ValidationException::withMessages([
            $field => __('auth.throttle', ['seconds' => $seconds, 'minutes' => ceil($seconds / 60)]),
        ]);
    }
}
