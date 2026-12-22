<?php

declare(strict_types=1);

namespace Noerd\Layout;

use Closure;

/**
 * The rule of a choice whose options come from data: an offered value, or one the record already holds.
 *
 * @internal
 */
final class OfferedChoice
{
    /**
     * @param  Closure(): (iterable<mixed>|null)  $offered  the values, asked when a value is judged; null checks nothing
     */
    public static function rule(Closure $offered, mixed $storedValue = null, bool $several = false): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($offered, $storedValue, $several): void {
            if ($value === null || ($several && ! is_array($value))) {
                return;
            }

            $stored = self::texts(is_array($storedValue) ? $storedValue : [$storedValue]);
            $chosen = $several ? $value : [$value];
            $added = array_filter($chosen, fn(mixed $choice): bool => ! is_scalar($choice) || ! in_array((string) $choice, $stored, true));

            if ($added === [] || ($values = $offered()) === null) {
                return;
            }

            $allowed = self::texts($values);

            if (array_any($added, fn(mixed $choice): bool => ! is_scalar($choice) || ! in_array((string) $choice, $allowed, true))) {
                $fail('validation.in')->translate();
            }
        };
    }

    /**
     * @param  iterable<mixed>  $values
     * @return list<string>
     */
    private static function texts(iterable $values): array
    {
        $texts = [];

        foreach ($values as $value) {
            if (is_scalar($value)) {
                $texts[] = (string) $value;
            }
        }

        return $texts;
    }
}
