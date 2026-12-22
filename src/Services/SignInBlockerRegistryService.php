<?php

declare(strict_types=1);

namespace Noerd\Services;

use Closure;
use Noerd\Models\NoerdUser;
use Throwable;

/**
 * Accounts that never sign in themselves; a blocker that throws counts as a refusal.
 */
final class SignInBlockerRegistryService
{
    /** @var array<string, Closure(NoerdUser): ?string> */
    private array $blockers = [];

    /**
     * @param  Closure(NoerdUser): ?string  $blocker
     */
    public function register(string $key, Closure $blocker): void
    {
        $this->blockers[$key] = $blocker;
    }

    /**
     * Why the account may not sign in, null when it may.
     */
    public function refusal(NoerdUser $user): ?string
    {
        foreach ($this->blockers as $blocker) {
            try {
                $reason = $blocker($user);
            } catch (Throwable $exception) {
                report($exception);

                return __('This account cannot sign in.');
            }

            if (is_string($reason) && $reason !== '') {
                return $reason;
            }
        }

        return null;
    }
}
