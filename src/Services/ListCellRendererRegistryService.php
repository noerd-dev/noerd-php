<?php

declare(strict_types=1);

namespace Noerd\Services;

/**
 * Custom cell renderers a list column opts into with `cell: {key}`; the type still formats the value.
 */
final class ListCellRendererRegistryService
{
    /** @var array<string, string> */
    private array $views = [];

    public function register(string $key, string $view): void
    {
        $this->views[$key] = $view;
    }

    public function has(string $key): bool
    {
        return isset($this->views[$key]);
    }

    public function get(string $key): ?string
    {
        return $this->views[$key] ?? null;
    }
}
