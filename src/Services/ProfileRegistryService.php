<?php

declare(strict_types=1);

namespace Noerd\Services;

use Closure;
use Noerd\Enums\Profile;

/**
 * The selectable user profiles; a registered profile's meaning comes from the authorization gates.
 */
final class ProfileRegistryService
{
    /** @var array<string, string|Closure(): string> */
    private array $profiles = [];

    private bool $seeded = false;

    public function register(string $key, string|Closure $label): void
    {
        $this->seedBuiltIns();

        $this->profiles[$key] = $label;
    }

    /**
     * Built-ins first, then registered profiles in registration order.
     *
     * @return array<string, string>
     */
    public function options(): array
    {
        $this->seedBuiltIns();

        $options = [];
        foreach ($this->profiles as $key => $label) {
            $options[$key] = $label instanceof Closure ? $label() : __($label);
        }

        return $options;
    }

    public function has(string $key): bool
    {
        $this->seedBuiltIns();

        return array_key_exists($key, $this->profiles);
    }

    public function get(string $key): ?string
    {
        return $this->options()[$key] ?? null;
    }

    private function seedBuiltIns(): void
    {
        if ($this->seeded) {
            return;
        }

        $this->seeded = true;
        foreach (Profile::cases() as $profile) {
            $this->profiles[$profile->value] = fn(): string => $profile->label();
        }
    }
}
