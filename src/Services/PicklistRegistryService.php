<?php

declare(strict_types=1);

namespace Noerd\Services;

/**
 * The named option providers, called with the search term and the list scope in the tenant of the call.
 */
final class PicklistRegistryService
{
    /** @var array<string, callable> */
    private array $providers = [];

    /**
     * Convert `value => label` answers into a list of `{value, label}`.
     *
     * @param  iterable<mixed>  $options
     * @return list<array{value: int|string, label: string}>
     */
    public static function normalize(iterable $options): array
    {
        $normalized = [];

        foreach ($options as $value => $label) {
            if (is_array($label) && array_key_exists('value', $label)) {
                $normalized[] = ['value' => $label['value'], 'label' => (string) ($label['label'] ?? $label['value'])];

                continue;
            }

            $normalized[] = ['value' => $value, 'label' => (string) $label];
        }

        return $normalized;
    }

    public function register(string $name, callable $provider): void
    {
        $this->providers[$name] = $provider;
    }

    public function has(string $name): bool
    {
        return isset($this->providers[$name]);
    }

    public function get(string $name): ?callable
    {
        return $this->providers[$name] ?? null;
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->providers);
    }
}
