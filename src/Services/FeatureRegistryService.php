<?php

declare(strict_types=1);

namespace Noerd\Services;

use Closure;

/**
 * The named features a navigation entry may ask for with `showIfFeature:`.
 */
final class FeatureRegistryService
{
    /** @var array<string, Closure(): bool> */
    private array $features = [];

    /**
     * @param  Closure(): bool  $enabled
     */
    public function register(string $name, Closure $enabled): void
    {
        $this->features[$name] = $enabled;
    }

    public function has(string $name): bool
    {
        return isset($this->features[$name]);
    }

    /**
     * A feature nobody registered is off.
     */
    public function enabled(string $name): bool
    {
        return isset($this->features[$name]) && ($this->features[$name])();
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->features);
    }
}
