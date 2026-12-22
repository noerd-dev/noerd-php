<?php

declare(strict_types=1);

namespace Noerd\Helpers;

/**
 * The dialog or action a YAML entry names.
 *
 * @internal
 */
final class StepName
{
    public static function of(mixed $entry): ?string
    {
        return self::dialogOf($entry) ?? self::actionOf($entry);
    }

    public static function dialogOf(mixed $entry): ?string
    {
        return self::string($entry, 'dialog');
    }

    public static function actionOf(mixed $entry): ?string
    {
        return self::string($entry, 'action');
    }

    private static function string(mixed $entry, string $key): ?string
    {
        $value = is_array($entry) ? ($entry[$key] ?? null) : null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
