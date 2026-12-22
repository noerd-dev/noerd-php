<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Noerd\Data\ThemeDefinition;
use Noerd\Services\ThemeRegistryService;

/**
 * The form theme of the installation (`noerd.appearance.theme`).
 *
 * @internal
 */
final class ThemeHelper
{
    public const FALLBACK_THEME = 'default';

    /**
     * An unregistered or internal theme falls back to the built-in default.
     */
    public static function current(): string
    {
        return self::definition()->name;
    }

    public static function definition(): ThemeDefinition
    {
        $theme = config('noerd.appearance.theme');
        $themeRegistryService = app(ThemeRegistryService::class);
        $definition = $themeRegistryService->get(is_string($theme) ? $theme : self::FALLBACK_THEME);

        return $definition->hidden ? $themeRegistryService->get(self::FALLBACK_THEME) : $definition;
    }
}
