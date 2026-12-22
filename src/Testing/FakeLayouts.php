<?php

declare(strict_types=1);

namespace Noerd\Testing;

use Closure;
use Noerd\Contracts\LayoutOverridesContract;

/**
 * The layouts a test shows instead of the shipped YAML, in front of the overrides of the installation.
 */
final class FakeLayouts implements LayoutOverridesContract
{
    /** @var array<string, Closure(array<string, mixed>): array<string, mixed>> */
    private array $layouts = [];

    public function __construct(private readonly ?LayoutOverridesContract $installed) {}

    /**
     * @param  Closure(array<string, mixed>): array<string, mixed>  $layout
     */
    public function add(string $component, Closure $layout): void
    {
        $this->layouts[$component] = $layout;
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  class-string|null  $modelClass
     * @return array<string, mixed>
     */
    public function apply(string $viewType, string $component, array $config, ?string $modelClass = null): array
    {
        $config = $this->installed?->apply($viewType, $component, $config, $modelClass) ?? $config;

        return isset($this->layouts[$component]) ? ($this->layouts[$component])($config) : $config;
    }

    public function listViews(string $component): array
    {
        return $this->installed?->listViews($component) ?? [];
    }

    public function filterListViews(string $component, array $views): array
    {
        return $this->installed?->filterListViews($component, $views) ?? $views;
    }
}
