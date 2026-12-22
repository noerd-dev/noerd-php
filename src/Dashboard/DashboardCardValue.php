<?php

declare(strict_types=1);

namespace Noerd\Dashboard;

use Noerd\Helpers\FormatHelper;
use Stringable;

/**
 * The value line of a dashboard card: a number is a count, any other string is shown as is.
 *
 * @internal
 */
final class DashboardCardValue
{
    public static function format(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_numeric($value)) {
            return FormatHelper::decimal((float) $value, 0);
        }

        return is_scalar($value) || $value instanceof Stringable ? (string) $value : null;
    }

    public static function isEmpty(mixed $value): bool
    {
        return is_numeric($value) ? (float) $value === 0.0 : self::format($value) === null || self::format($value) === '';
    }
}
