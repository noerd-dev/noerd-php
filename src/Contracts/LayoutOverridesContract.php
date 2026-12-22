<?php

declare(strict_types=1);

namespace Noerd\Contracts;

/**
 * Changes lists and forms after their YAML was read; `$component` comes without its namespace.
 */
interface LayoutOverridesContract
{
    /**
     * @param  string  $viewType  `list` or `detail`
     * @param  array<string, mixed>  $config
     * @param  class-string|null  $modelClass
     * @return array<string, mixed>
     */
    public function apply(string $viewType, string $component, array $config, ?string $modelClass = null): array;

    /**
     * Further views of a list.
     *
     * @return array<string, string> key => title
     */
    public function listViews(string $component): array;

    /**
     * The views the person may see.
     *
     * @param  array<string, array{key: string, app: string, appLabel: string, title: string}>  $views
     * @return array<string, array{key: string, app: string, appLabel: string, title: string}>
     */
    public function filterListViews(string $component, array $views): array;
}
