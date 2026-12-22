<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Illuminate\Database\Eloquent\Model;

/**
 * What a list column shows by default: the type of its DB column.
 */
final class ListColumnIntrospection
{
    /**
     * Types missing here render as text; `year` on purpose, the number format would group it.
     */
    public const COLUMN_TYPE_MAP = [
        'tinyint' => 'number',
        'boolean' => 'bool',
        'bool' => 'bool',
        'int' => 'number',
        'integer' => 'number',
        'bigint' => 'number',
        'mediumint' => 'number',
        'smallint' => 'number',
        'int2' => 'number',
        'int4' => 'number',
        'int8' => 'number',
        'decimal' => 'number',
        'numeric' => 'number',
        'float' => 'number',
        'float4' => 'number',
        'float8' => 'number',
        'double' => 'number',
        'real' => 'number',
        'date' => 'date',
        'datetime' => 'datetime',
        'timestamp' => 'datetime',
        'timestamptz' => 'datetime',
        'time' => 'time',
        'timetz' => 'time',
    ];

    /** @var array<class-string<Model>, Model> */
    private static array $instances = [];

    /**
     * @param  class-string<Model>  $modelClass
     */
    public static function instance(string $modelClass): Model
    {
        return self::$instances[$modelClass] ??= new $modelClass();
    }

    /**
     * Only `tinyint(1)` is a boolean: a probability of 37 must never show as a yes/no cell.
     */
    public static function columnType(string $dbType): ?string
    {
        $dbType = mb_strtolower(mb_trim($dbType));

        if (preg_match('/^tinyint\s*\(\s*1\s*\)/', $dbType) === 1) {
            return 'bool';
        }

        $baseType = preg_split('/[\s(]/', $dbType, 2)[0] ?? '';

        return self::COLUMN_TYPE_MAP[$baseType] ?? null;
    }

    /**
     * @return array<string, string>
     */
    public static function schemaTypes(string $table): array
    {
        $types = [];
        foreach (SchemaColumnCache::columns($table) as $name => $column) {
            $type = self::columnType((string) ($column['type'] ?? $column['type_name']));
            if ($type !== null) {
                $types[$name] = $type;
            }
        }

        return $types;
    }

    /**
     * Give columns without `type:` their DB type and right-align numbers without `align:`.
     *
     * @param  array<string, mixed>  $listSettings
     * @return array<string, mixed>
     */
    public static function applyAutoTypes(array $listSettings, ?Model $model): array
    {
        if ($model === null) {
            return $listSettings;
        }

        $types = self::schemaTypes($model->getTable());

        foreach ($listSettings['columns'] ?? [] as $i => $column) {
            if (! isset($column['type'])) {
                $field = $column['field'] ?? null;
                if (is_string($field) && isset($types[$field])) {
                    $listSettings['columns'][$i]['type'] = $column['type'] = $types[$field];
                }
            }

            if (! isset($column['align']) && in_array($column['type'] ?? 'text', ['number', 'currency'], true)) {
                $listSettings['columns'][$i]['align'] = 'right';
            }
        }

        return $listSettings;
    }

    public static function clear(): void
    {
        self::$instances = [];
    }
}
