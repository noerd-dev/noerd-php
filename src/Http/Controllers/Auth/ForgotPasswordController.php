<?php

declare(strict_types=1);

namespace Noerd\Http\Controllers\Auth;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Noerd\Helpers\NoerdAuth;

/**
 * @internal
 */
final class ForgotPasswordController
{
    public function create(): Response
    {
        abort_unless(NoerdAuth::passwordLoginEnabled(), 404);

        return Inertia::render('noerd/auth/ForgotPassword', [
            'title' => __('Forgot password'),
            'description' => __('Enter your email to receive a password reset link'),
            'loginUrl' => route('noerd.login', absolute: false),
            'status' => session('status'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(NoerdAuth::passwordLoginEnabled(), 404);

        $input = $request->validate(['email' => ['required', 'string', 'email']]);

        // The broker throttles per account; this keeps one address from mailing many accounts.
        $key = 'noerd-password-reset|' . $request->ip();

        if (RateLimiter::tooManyAttempts($key, 5)) {
            $seconds = RateLimiter::availableIn($key);

            throw ValidationException::withMessages([
                'email' => __('auth.throttle', ['seconds' => $seconds, 'minutes' => ceil($seconds / 60)]),
            ]);
        }

        RateLimiter::hit($key, 600);
        NoerdAuth::broker()->sendResetLink(['email' => $input['email']]);

        // The same answer whether the account exists or not.
        return back()->with('status', __('A reset link will be sent if the account exists.'));
    }
}
