<?php

declare(strict_types=1);

namespace Noerd\Enums;

/**
 * The built-in user profiles; modules may register more, which the core alone allows nothing.
 */
enum Profile: string
{
    /**
     * Setup access and bypassing every permission check.
     */
    case Admin = 'ADMIN';

    case User = 'USER';

    public function label(): string
    {
        return match ($this) {
            self::Admin => __('Admin'),
            self::User => __('User'),
        };
    }
}
