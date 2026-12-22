<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use BackedEnum;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Whether a value a client sent is the stored one, whatever type it travelled as.
 *
 * @internal
 */
final class SameValue
{
    public static function of(mixed $sent, mixed $held): bool
    {
        if ($held instanceof DateTimeInterface) {
            try {
                return $sent !== null && Carbon::parse((string) $sent)->equalTo($held);
            } catch (Throwable) {
                return false;
            }
        }

        if (is_array($sent) || is_array($held)) {
            return json_encode($sent) === json_encode($held);
        }

        return self::comparable($sent) === self::comparable($held);
    }

    private static function comparable(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? '1' : '0',
            is_scalar($value) => (string) $value,
            $value instanceof BackedEnum => (string) $value->value,
            default => (string) json_encode($value),
        };
    }
}
