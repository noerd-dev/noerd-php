<?php

declare(strict_types=1);

namespace Noerd\Layout;

use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Noerd\Helpers\FormatHelper;

/**
 * Excel-style column filters ('>0', '<=10', 'rot'); the value is always a binding, never SQL text.
 */
final class ColumnFilterParser
{
    /**
     * @return array{op: ?string, value: string}
     */
    public static function parse(string $raw): array
    {
        if (preg_match('/^\s*(>=|<=|!=|<>|=|>|<)\s*(.*)$/u', $raw, $matches)) {
            return [
                'op' => $matches[1] === '<>' ? '!=' : $matches[1],
                'value' => mb_trim($matches[2]),
            ];
        }

        return ['op' => null, 'value' => mb_trim($raw)];
    }

    /**
     * A bare `=` asks for empty values (true), a bare `!=` for set ones (false).
     */
    public static function emptiness(string $raw): ?bool
    {
        return match (mb_trim($raw)) {
            '=' => true,
            '!=', '<>' => false,
            default => null,
        };
    }

    /**
     * Whether the input names no value its column can be compared with: such a filter does not apply.
     */
    public static function unreadable(string $type, string $raw): bool
    {
        if (mb_trim($raw) === '' || self::emptiness($raw) !== null) {
            return false;
        }

        ['op' => $op, 'value' => $value] = self::parse($raw);

        return match (true) {
            $value === '' => true,
            in_array($type, ['bool', 'boolCheck'], true) => ! self::isEquality($op) || self::parseBool($value) === null,
            in_array($type, ['number', 'currency'], true) => self::parseNumber($value) === null,
            in_array($type, ['date', 'datetime'], true) => self::parseDate($value) === null,
            default => false,
        };
    }

    /**
     * @param  Builder<Model>  $query
     */
    public static function apply(Builder $query, string $field, string $type, string $raw): void
    {
        if (mb_trim($raw) === '') {
            return;
        }

        $wantEmpty = self::emptiness($raw);
        if ($wantEmpty !== null) {
            self::applyEmptiness($query, $field, $type, $wantEmpty);

            return;
        }

        match (true) {
            in_array($type, ['bool', 'boolCheck'], true) => self::applyBool($query, $field, $raw),
            in_array($type, ['number', 'currency'], true) => self::applyNumber($query, $field, $raw),
            in_array($type, ['date', 'datetime'], true) => self::applyDate($query, $field, $raw),
            in_array($type, ['badge', 'select'], true) => self::applyChoice($query, $field, $raw),
            default => self::applyText($query, $field, $raw),
        };
    }

    /**
     * The explicit `!` escape works on every driver: sqlite has no default LIKE escape. A value inside JSON is binary to
     * MySQL and MariaDB, so it gets a collation that ignores case like the one of a text column.
     *
     * @param  Builder<Model>  $query
     */
    public static function applyLikeContains(Builder $query, string $field, string $value, string $boolean = 'and'): void
    {
        $wrapped = $query->getQuery()->getGrammar()->wrap($field);

        if (str_contains($field, '->') && in_array($query->getModel()->getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $wrapped = "convert({$wrapped} using utf8mb4) collate utf8mb4_unicode_ci";
        }

        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);

        $query->whereRaw("{$wrapped} like ? escape '!'", ['%' . $escaped . '%'], $boolean);
    }

    /**
     * "Empty" and "not equal" include rows without a related record at all.
     *
     * @param  Builder<Model>  $query
     */
    public static function applyRelation(Builder $query, string $relation, string $field, string $type, string $raw): void
    {
        if (self::unreadable($type, $raw)) {
            return;
        }

        $wantEmpty = self::emptiness($raw);

        if ($wantEmpty === null) {
            ['op' => $op, 'value' => $value] = self::parse($raw);

            if ($op === '!=') {
                $query->whereDoesntHave($relation, fn(Builder $related) => self::apply($related, $field, $type, "={$value}"));

                return;
            }

            $query->whereHas($relation, fn(Builder $related) => self::apply($related, $field, $type, $raw));

            return;
        }

        $notEmpty = fn(Builder $related) => self::applyNotEmpty($related, $field, $type);

        $wantEmpty ? $query->whereDoesntHave($relation, $notEmpty) : $query->whereHas($relation, $notEmpty);
    }

    /**
     * @param  Builder<Model>  $query
     */
    private static function applyNotEmpty(Builder $query, string $field, string $type): void
    {
        $query->whereNotNull($field);

        if (self::comparesEmptyString($field, $type)) {
            $query->where($field, '!=', '');
        }
    }

    /**
     * Empty means NULL or, for string-like targets, the empty string.
     *
     * @param  Builder<Model>  $query
     */
    private static function applyEmptiness(Builder $query, string $field, string $type, bool $wantEmpty): void
    {
        if (! $wantEmpty) {
            self::applyNotEmpty($query, $field, $type);

            return;
        }

        if (! self::comparesEmptyString($field, $type)) {
            $query->whereNull($field);

            return;
        }

        $query->where(fn(Builder $nested) => $nested->whereNull($field)->orWhere($field, '=', ''));
    }

    /**
     * Comparing a MySQL DATE column with '' is not portable, so only string-like targets are.
     */
    private static function comparesEmptyString(string $field, string $type): bool
    {
        return str_contains($field, '->')
            || ! in_array($type, ['number', 'currency', 'date', 'datetime', 'bool', 'boolCheck'], true);
    }

    /**
     * @param  Builder<Model>  $query
     */
    private static function applyBool(Builder $query, string $field, string $raw): void
    {
        ['op' => $op, 'value' => $value] = self::parse($raw);

        $bool = self::parseBool($value);
        if ($bool === null || ! self::isEquality($op)) {
            return;
        }

        self::compare($query, $field, $op, $bool);
    }

    /**
     * @param  Builder<Model>  $query
     */
    private static function applyChoice(Builder $query, string $field, string $raw): void
    {
        ['op' => $op, 'value' => $value] = self::parse($raw);

        self::isEquality($op)
            ? self::compare($query, $field, $op, $value)
            : $query->where($field, '=', mb_trim($raw));
    }

    /**
     * SQL finds no NULL with `!=`, but an empty value is not the named one either.
     *
     * @param  Builder<Model>  $query
     */
    private static function compare(Builder $query, string $field, ?string $op, mixed $value, string $method = 'where'): void
    {
        if ($op !== '!=') {
            $query->{$method}($field, $op ?? '=', $value);

            return;
        }

        $query->where(fn(Builder $nested) => $nested->{$method}($field, '!=', $value)->orWhereNull($field));
    }

    /**
     * @param  Builder<Model>  $query
     */
    private static function applyNumber(Builder $query, string $field, string $raw): void
    {
        ['op' => $op, 'value' => $value] = self::parse($raw);

        $number = self::parseNumber($value);
        if ($number === null) {
            return;
        }

        // SQLite compares json_extract() by type: a float bound as a string never matches a JSON number.
        self::compare($query, $field, $op, $number);
    }

    /**
     * @param  Builder<Model>  $query
     */
    private static function applyDate(Builder $query, string $field, string $raw): void
    {
        ['op' => $op, 'value' => $value] = self::parse($raw);

        $date = self::parseDate($value);
        if ($date === null) {
            return;
        }

        self::compare($query, $field, $op, $date->toDateString(), 'whereDate');
    }

    /**
     * @param  Builder<Model>  $query
     */
    private static function applyText(Builder $query, string $field, string $raw): void
    {
        ['op' => $op, 'value' => $value] = self::parse($raw);

        if ($value === '') {
            return;
        }

        if ($op === null) {
            self::applyLikeContains($query, $field, $value);

            return;
        }

        self::compare($query, $field, $op, $value);
    }

    private static function isEquality(?string $op): bool
    {
        return in_array($op, [null, '=', '!='], true);
    }

    private static function parseBool(string $value): ?bool
    {
        return match (mb_strtolower($value)) {
            '1', 'true' => true,
            '0', 'false' => false,
            default => null,
        };
    }

    private static function parseNumber(string $value): int|float|null
    {
        $value = str_replace(',', '.', self::withoutGrouping($value));

        if (! is_numeric($value) || ! is_finite($number = (float) $value)) {
            return null;
        }

        return abs($number) < PHP_INT_MAX && $number === (float) (int) $number ? (int) $number : $number;
    }

    /**
     * `1.000,50` or `1,000.50` without the thousands separators of the reader's notation.
     */
    private static function withoutGrouping(string $value): string
    {
        ['decimal' => $decimal, 'group' => $group] = FormatHelper::numberSymbols(FormatHelper::locale());

        $separator = match (true) {
            $group === '' => null,
            preg_match('/^\s$/u', $group) === 1 => '\s',
            in_array($group, ["'", '’'], true) => "['’]",
            default => preg_quote($group, '/'),
        };

        if ($separator === null || preg_match("/^[+-]?[1-9]\d{0,2}(?:{$separator}\d{3})+(?:" . preg_quote($decimal, '/') . '\d+)?$/u', $value) !== 1) {
            return $value;
        }

        return (string) preg_replace("/{$separator}/u", '', $value);
    }

    /**
     * An ISO date, a date as the reader writes it (a year of two digits too) or words such as `yesterday`.
     */
    private static function parseDate(string $value): ?Carbon
    {
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})(?:[T ].*)?$/', $value, $parts) === 1) {
            [, $year, $month, $day] = $parts;
        } elseif (preg_match('#^(\d{1,2})([./-])(\d{1,2})\2(\d{4}|\d{2})$#', $value, $parts) === 1) {
            $monthFirst = $parts[2] !== '.' && str_starts_with((string) (Carbon::now()->locale(FormatHelper::locale())->getIsoFormats()['L'] ?? ''), 'M');
            [$day, $month] = $monthFirst ? [$parts[3], $parts[1]] : [$parts[1], $parts[3]];
            $year = mb_strlen($parts[4]) === 2 ? '20' . $parts[4] : $parts[4];
        } elseif (preg_match('/\pL/u', $value) === 1) {
            try {
                return Carbon::parse($value);
            } catch (InvalidFormatException) {
                return null;
            }
        } else {
            return null;
        }

        return checkdate((int) $month, (int) $day, (int) $year) ? Carbon::create((int) $year, (int) $month, (int) $day) : null;
    }
}
