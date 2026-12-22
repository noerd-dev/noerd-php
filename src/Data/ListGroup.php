<?php

declare(strict_types=1);

namespace Noerd\Data;

use Illuminate\Support\Carbon;

/**
 * The `groupBy:` of a list YAML: the column its rows are grouped by and what a group sums up.
 *
 * @internal
 */
final readonly class ListGroup
{
    /**
     * @param  list<string>  $sum
     */
    private function __construct(
        public string $field,
        public string $direction,
        public ?string $heading,
        public array $sum,
    ) {}

    /**
     * @param  array<string, mixed>  $config
     */
    public static function of(array $config): ?self
    {
        $group = $config['groupBy'] ?? null;
        $group = is_string($group) ? ['field' => $group] : $group;

        if (! is_array($group) || ! is_string($group['field'] ?? null) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $group['field']) !== 1) {
            return null;
        }

        return new self(
            $group['field'],
            ($group['direction'] ?? 'asc') === 'desc' ? 'desc' : 'asc',
            is_string($group['heading'] ?? null) ? $group['heading'] : null,
            array_values(array_filter(is_array($group['sum'] ?? null) ? $group['sum'] : [], fn(mixed $field): bool => is_string($field) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $field) === 1)),
        );
    }

    /**
     * The same key for the value of a row and the value the database groups by.
     */
    public static function key(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? '1' : '0',
            is_string($value) && preg_match('/^\d{4}-\d\d-\d\d[T ]\d\d:\d\d/', $value) === 1 => Carbon::parse($value)->utc()->format('Y-m-d H:i:s'),
            is_string($value) && preg_match('/^\d{4}-\d\d-\d\d$/', $value) === 1 => $value . ' 00:00:00',
            is_scalar($value) => (string) $value,
            default => '',
        };
    }
}
