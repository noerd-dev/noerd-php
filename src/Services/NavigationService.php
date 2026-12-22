<?php

declare(strict_types=1);

namespace Noerd\Services;

use Noerd\Helpers\ShellState;
use Noerd\Helpers\StaticConfigHelper;

/**
 * @internal
 */
final class NavigationService
{
    /** @var list<array<string, mixed>> */
    private array $blocks = [];

    public function __construct()
    {
        foreach (StaticConfigHelper::getNavigationStructure() ?? [] as $block) {
            $block['show'] = ShellState::blockMenuVisible((string) ($block['title'] ?? ''));
            $this->blocks[] = $block;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function blocks(): array
    {
        return $this->blocks;
    }
}
