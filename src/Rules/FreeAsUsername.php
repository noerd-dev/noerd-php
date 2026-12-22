<?php

declare(strict_types=1);

namespace Noerd\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Noerd\Models\NoerdUser;

/**
 * While usernames are off an e-mail address becomes the username, so it must not be another account's.
 */
class FreeAsUsername implements ValidationRule
{
    public function __construct(private readonly ?NoerdUser $ignore = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        $taken = NoerdUser::query()
            ->where('username', mb_strtolower(mb_trim($value)))
            ->when($this->ignore?->exists, fn($query) => $query->whereKeyNot($this->ignore->getKey()))
            ->exists();

        if ($taken) {
            $fail(__('validation.unique'));
        }
    }
}
