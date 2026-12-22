<?php

declare(strict_types=1);

namespace Noerd\Contracts;

/**
 * A source of navigation entries generated at runtime.
 *
 * @internal
 */
interface DynamicNavigationProviderContract
{
    public function type(): string;

    /**
     * The navigation items; a block names an item by its `key` under `only:`.
     *
     * @return array<int, array{key?: string, title: string, link: string, icon?: string}>
     */
    public function items(): array;
}
