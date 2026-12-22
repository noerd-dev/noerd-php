<?php

declare(strict_types=1);

namespace Noerd\Http\Controllers\Auth;

use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Noerd\Helpers\NoerdAuth;

/**
 * @internal
 */
final class ResetPasswordController
{
    public function create(Request $request, string $token): Response
    {
        abort_unless(NoerdAuth::passwordLoginEnabled(), 404);

        return Inertia::render('noerd/auth/ResetPassword', [
            'title' => __('Reset password'),
            'description' => __('Enter your new password below'),
            'token' => $token,
            'email' => (string) $request->query('email', ''),
            'updateUrl' => route('noerd.password.update', absolute: false),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(NoerdAuth::passwordLoginEnabled(), 404);

        $input = $request->validate([
            'token' => ['required'],
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string', 'confirmed', Rules\Password::defaults()],
        ]);

        $status = NoerdAuth::broker()->reset(
            [...$input, 'password_confirmation' => $request->input('password_confirmation')],
            function ($user) use ($input): void {
                $user->forceFill([
                    'password' => Hash::make($input['password']),
                    'remember_token' => Str::random(60),
                ])->save();

                event(new PasswordReset($user));
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            // One message for every reason: an unknown address must not be told from an expired link.
            throw ValidationException::withMessages(['email' => __(Password::INVALID_TOKEN)]);
        }

        return redirect()->route('noerd.login')->with('status', __($status));
    }
}
