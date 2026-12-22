<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Illuminate\Contracts\Auth\PasswordBroker;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password;
use Noerd\Models\NoerdUser;

/**
 * Noerd's own auth guard, user provider and password broker; the host's default guard is never used.
 */
final class NoerdAuth
{
    public const GUARD = 'noerd';

    public const PROVIDER = 'noerd_users';

    public const BROKER = 'noerd_users';

    public static function guardName(): string
    {
        return self::GUARD;
    }

    public static function guard(): StatefulGuard
    {
        /** @var StatefulGuard */
        return Auth::guard(self::guardName());
    }

    /**
     * Null for a guest and for anything a host's guard hands back that is no NoerdUser.
     */
    public static function user(): ?NoerdUser
    {
        $user = self::guard()->user();

        return $user instanceof NoerdUser ? $user : null;
    }

    public static function id(): int|string|null
    {
        return self::guard()->id();
    }

    public static function check(): bool
    {
        return self::guard()->check();
    }

    public static function passwordLoginEnabled(): bool
    {
        return (bool) config('noerd.features.password_login', true);
    }

    public static function usernameLoginEnabled(): bool
    {
        return (bool) config('noerd.features.username_login', false);
    }

    public static function accountDeletionEnabled(): bool
    {
        return (bool) config('noerd.features.account_deletion', true);
    }

    /**
     * @internal Read by the core provider when it registers the noerd guard.
     */
    public static function providerName(): string
    {
        return self::PROVIDER;
    }

    /**
     * @internal Read by the core provider when it registers the noerd guard.
     */
    public static function brokerName(): string
    {
        return self::BROKER;
    }

    /**
     * @internal Read by the core provider when it registers the noerd guard.
     */
    public static function broker(): PasswordBroker
    {
        return Password::broker(self::brokerName());
    }
}
