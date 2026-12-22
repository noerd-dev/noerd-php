<?php

declare(strict_types=1);

namespace Noerd\Helpers;

/**
 * Lucide icons by kebab-case name, and icons a module registered (`{module}::icons.{name}`).
 */
final class IconHelper
{
    public const PREFIX = 'lucide:';

    /**
     * @var list<string>|null
     */
    private static ?array $names = null;

    /**
     * The Lucide names the frontend pins, shipped as resources/data/lucide-icons.json.
     *
     * @return list<string>
     */
    public static function names(): array
    {
        if (self::$names !== null) {
            return self::$names;
        }

        $names = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/data/lucide-icons.json'), true);
        $names = is_array($names) ? array_values(array_filter($names, is_string(...))) : [];

        sort($names);

        return self::$names = $names;
    }

    /**
     * Whether the frontend can draw the icon: a Lucide name or a registered component.
     */
    public static function isKnown(?string $icon): bool
    {
        if ($icon === null || $icon === '') {
            return false;
        }

        if (self::isRegistered($icon)) {
            return true;
        }

        return in_array(self::lucideName($icon), self::names(), true);
    }

    /**
     * A bare Lucide name is stored as `lucide:{name}`, anything else as given.
     */
    public static function forApp(string $icon): string
    {
        $icon = mb_trim($icon);

        return preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $icon) === 1 ? self::PREFIX . $icon : $icon;
    }

    private static function isRegistered(string $icon): bool
    {
        return preg_match('/^[a-z0-9_-]+::icons\.[a-z0-9._-]+$/', $icon) === 1;
    }

    private static function lucideName(string $icon): string
    {
        return str_starts_with($icon, self::PREFIX) ? mb_substr($icon, mb_strlen(self::PREFIX)) : $icon;
    }
}
