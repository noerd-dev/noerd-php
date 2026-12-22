<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Illuminate\Support\Facades\Schema;

/**
 * Process-wide cache of a table's columns: Schema::hasColumn() queries on every call.
 */
final class SchemaColumnCache
{
    /** @var array<string, array<string, array<string, mixed>>> keyed by `connection|table` */
    private static array $columnsByTable = [];

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function columns(string $table, ?string $connection = null): array
    {
        $connection ??= (string) config('database.default');

        return self::$columnsByTable["{$connection}|{$table}"]
            ??= collect(Schema::connection($connection)->getColumns($table))->keyBy('name')->all();
    }

    public static function hasColumn(string $table, string $column, ?string $connection = null): bool
    {
        return array_key_exists($column, self::columns($table, $connection));
    }

    public static function clear(): void
    {
        self::$columnsByTable = [];
    }
}
