<?php

declare(strict_types=1);

namespace Noerd\Commands\Concerns;

use function Laravel\Prompts\search;

use Noerd\Helpers\IconHelper;

/**
 * Tenant-app icons are Lucide icons stored as `lucide:{name}`.
 */
trait AsksForIcon
{
    protected function askForIcon(): string
    {
        $icons = IconHelper::names();

        return search(
            label: 'Search for a Lucide icon',
            options: fn(string $search) => collect($icons)
                ->filter(fn($icon) => empty($search) || str_contains($icon, $search))
                ->mapWithKeys(fn($icon) => [
                    IconHelper::PREFIX . $icon => $icon,
                ])
                ->all(),
            placeholder: 'Type to search icons (e.g., "arrow", "settings", "user")...',
        );
    }

    /**
     * A bare name becomes `lucide:{name}`; a prefixed value or a registered component is kept.
     */
    protected function normalizeIcon(string $icon): string
    {
        return IconHelper::forApp($icon);
    }
}
