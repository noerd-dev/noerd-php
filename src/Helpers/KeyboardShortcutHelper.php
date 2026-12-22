<?php

declare(strict_types=1);

namespace Noerd\Helpers;

/**
 * A configured keyboard shortcut as the string the frontend matches and its badge text.
 */
final class KeyboardShortcutHelper
{
    private const KEY_SYMBOLS = [
        'enter' => '↵',
        'backspace' => '⌫',
        'delete' => '⌦',
        'escape' => '⎋',
        'tab' => '⇥',
    ];

    /**
     * @return array{shortcut: string, badge: string}
     */
    public static function parse(string $configKey, string $default): array
    {
        $shortcut = config("noerd.keyboard_shortcuts.{$configKey}", $default);

        return [
            'shortcut' => $shortcut,
            'badge' => self::buildBadge($shortcut),
        ];
    }

    /**
     * @return array{modifiers: string[], key: string}
     */
    private static function parseShortcutString(string $shortcut): array
    {
        $parts = array_map('trim', explode('+', mb_strtolower($shortcut)));
        $key = array_pop($parts);

        return ['modifiers' => $parts, 'key' => $key];
    }

    private static function buildBadge(string $shortcut): string
    {
        ['modifiers' => $modifiers, 'key' => $key] = self::parseShortcutString($shortcut);

        $isMac = self::isMac();
        $badge = [];

        if (in_array('ctrl', $modifiers, true)) {
            $badge[] = $isMac ? '⌘' : 'Ctrl';
        }
        if (in_array('meta', $modifiers, true)) {
            $badge[] = $isMac ? '⌘' : 'Win';
        }
        if (in_array('alt', $modifiers, true)) {
            $badge[] = $isMac ? '⌥' : 'Alt';
        }
        if (in_array('shift', $modifiers, true)) {
            $badge[] = '⇧';
        }

        $badge[] = self::KEY_SYMBOLS[$key] ?? mb_strtolower($key);

        return implode('+', $badge);
    }

    private static function isMac(): bool
    {
        return str_contains(request()->header('User-Agent', ''), 'Mac');
    }
}
