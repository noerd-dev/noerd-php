<?php

declare(strict_types=1);

namespace Noerd\Http\Controllers\Auth;

use Illuminate\Auth\Events\Lockout;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Noerd\Helpers\LandingPage;
use Noerd\Helpers\NoerdAuth;
use Noerd\Shell\ShellRegistry;

/**
 * @internal
 */
final class LoginController
{
    public function create(): Response
    {
        $passwordLogin = NoerdAuth::passwordLoginEnabled();
        $usernameLogin = NoerdAuth::usernameLoginEnabled();

        return Inertia::render('noerd/auth/Login', [
            'title' => __('Log in to your account'),
            'description' => match (true) {
                ! $passwordLogin => __('Choose how you want to log in'),
                $usernameLogin => __('Enter your username and your password below to log in'),
                default => __('Enter your email and password below to log in'),
            },
            'loginLabel' => $usernameLogin ? __('Username') : __('Email address'),
            'passwordLogin' => $passwordLogin,
            'usernameLogin' => $usernameLogin,
            'forgotPasswordUrl' => $passwordLogin && Route::has('noerd.password.request') ? route('noerd.password.request', absolute: false) : null,
            'status' => session('status'),
            'entries' => app(ShellRegistry::class)->loginEntries(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(NoerdAuth::passwordLoginEnabled(), 404);

        $input = $request->validate([
            'login' => NoerdAuth::usernameLoginEnabled() ? 'required|string|max:255' : 'required|string|email',
            'password' => 'required|string',
            'remember' => 'boolean',
        ]);

        $throttleKey = Str::transliterate(Str::lower(mb_trim($input['login'])) . '|' . $request->ip());
        $ipKey = 'noerd-login|' . $request->ip();
        $this->ensureIsNotRateLimited($request, $throttleKey, $ipKey);

        $credentials = ['login' => $input['login'], 'password' => $input['password']];

        if (! NoerdAuth::guard()->attempt($credentials, (bool) ($input['remember'] ?? false))) {
            RateLimiter::hit($throttleKey);
            RateLimiter::hit($ipKey);

            throw ValidationException::withMessages(['login' => __('auth.failed')]);
        }

        RateLimiter::clear($throttleKey);
        $request->session()->regenerate();

        return redirect()->to($request->session()->pull('url.intended') ?? LandingPage::path());
    }

    /**
     * Per account and address (5), and per address across every account (20):
     * the second one stops trying one password on many accounts.
     */
    private function ensureIsNotRateLimited(Request $request, string $throttleKey, string $ipKey): void
    {
        $key = match (true) {
            RateLimiter::tooManyAttempts($throttleKey, 5) => $throttleKey,
            RateLimiter::tooManyAttempts($ipKey, 20) => $ipKey,
            default => null,
        };

        if ($key === null) {
            return;
        }

        event(new Lockout($request));
        $seconds = RateLimiter::availableIn($key);

        throw ValidationException::withMessages([
            'login' => __('auth.throttle', ['seconds' => $seconds, 'minutes' => ceil($seconds / 60)]),
        ]);
    }
}
