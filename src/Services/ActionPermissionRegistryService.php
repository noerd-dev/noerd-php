<?php

declare(strict_types=1);

namespace Noerd\Services;

use InvalidArgumentException;

/**
 * The named action permissions the modules declare; an action checked but never registered cannot be granted.
 */
final class ActionPermissionRegistryService
{
    /** @var array<string, string> */
    private array $actions = [];

    public function register(string $key, string $label): void
    {
        if (! preg_match('/^[a-z0-9_]+$/', $key)) {
            throw new InvalidArgumentException(
                "Action permission key [{$key}] must be snake_case ([a-z0-9_]).",
            );
        }

        $this->actions[$key] = $label;
    }

    /**
     * @return array<string, string>
     */
    public function all(): array
    {
        $actions = $this->actions;
        ksort($actions);

        return $actions;
    }
}
