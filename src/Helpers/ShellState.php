<?php

declare(strict_types=1);

namespace Noerd\Helpers;

/**
 * The per-session layout preferences: sidebar, app bar and collapsed navigation blocks.
 *
 * @internal
 */
final class ShellState
{
    private const SIDEBAR_HIDDEN = 'hide_sidebar';

    private const APP_BAR_HIDDEN = 'hide_appbar';

    private const BLOCK_MENU_HIDDEN = 'navi_hidden_';

    public static function sidebarVisible(): bool
    {
        return ! session(self::SIDEBAR_HIDDEN);
    }

    public static function setSidebarVisible(bool $visible): void
    {
        self::setVisible(self::SIDEBAR_HIDDEN, $visible);
    }

    public static function appBarEnabled(): bool
    {
        return ! config('noerd.sidebar.hide_app_bar', false);
    }

    public static function appBarVisible(): bool
    {
        return self::appBarEnabled() && ! session(self::APP_BAR_HIDDEN);
    }

    public static function setAppBarVisible(bool $visible): void
    {
        self::setVisible(self::APP_BAR_HIDDEN, $visible);
    }

    public static function blockMenuVisible(string $title): bool
    {
        return ! session(self::BLOCK_MENU_HIDDEN . $title);
    }

    public static function setBlockMenuVisible(string $title, bool $visible): void
    {
        self::setVisible(self::BLOCK_MENU_HIDDEN . $title, $visible);
    }

    /**
     * Stored as the absence of a hidden flag, so a fresh session shows everything.
     */
    private static function setVisible(string $hiddenKey, bool $visible): void
    {
        $visible ? session()->forget($hiddenKey) : session([$hiddenKey => true]);
    }
}
