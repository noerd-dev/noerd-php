<?php

declare(strict_types=1);

namespace Noerd\Resources\Definition;

use BackedEnum;
use Error;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Noerd\Helpers\ListColumnIntrospection;
use Noerd\Helpers\SecretNames;
use Noerd\Resources\Resource;
use Noerd\Resources\ResourceRegistry;
use ReflectionProperty;
use WeakMap;

/**
 * The fields of a resource read off the table of its model.
 *
 * @internal
 */
final class TableFields
{
    private const ARRAY_CASTS = ['array', 'json', 'object', 'collection'];

    /** @var WeakMap<ResourceDefinition, array<string, array<string, mixed>>>|null */
    private static ?WeakMap $specs = null;

    /** @var array<string, list<array<string, mixed>>> connection and table => columns */
    private static array $columns = [];

    /** @var array<string, ResourceDefinition|false>|null table => its resource, false while several claim it */
    private static ?array $tables = null;

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function specs(ResourceDefinition $definition): array
    {
        self::$specs ??= new WeakMap();

        if (isset(self::$specs[$definition])) {
            return self::$specs[$definition];
        }

        $columns = self::columnSpecs($definition);

        // A missing table (before the migrations) is asked again, everything else is derived once.
        if ($columns === []) {
            return [];
        }

        $specs = $columns;
        $specs = self::flag($specs, 'sortable', $definition->sort);

        return self::$specs[$definition] = $specs;
    }

    /**
     * @return list<string>
     */
    public static function columnNames(ResourceDefinition $definition): array
    {
        return array_column(self::columns(self::model($definition)), 'name');
    }

    public static function forget(): void
    {
        self::$specs = null;
        self::$columns = [];
        self::$tables = null;
    }

    /**
     * @param  array<string, mixed>  $column
     * @return array<string, mixed>
     */
    public static function columnSpec(Model $model, array $column, ?string $reference = null): array
    {
        $name = (string) $column['name'];
        $declaredType = (string) ($column['type'] ?? $column['type_name'] ?? '');
        $dbType = mb_strtolower($declaredType);
        $cast = $model->getCasts()[$name] ?? null;

        if ($reference !== null) {
            return ['type' => 'reference', 'resource' => $reference];
        }

        if (($values = self::enumValues($cast, $declaredType)) !== null) {
            return ['type' => 'enum', 'values' => $values];
        }

        $spec = ['type' => self::type($cast, $dbType, (string) ($column['type_name'] ?? ''))];

        // A fixed-width char holds a code, so only a varchar gets a length rule.
        if ($spec['type'] === 'string' && preg_match('/^varchar\((\d+)\)/', $dbType, $match) === 1) {
            $spec['max'] = (int) $match[1];
        }

        return $spec;
    }

    /**
     * `Model::unguard()` empties getGuarded(), so the names a model guards are read off its property.
     *
     * @return list<string>
     */
    private static function guarded(Model $model): array
    {
        $declared = (new ReflectionProperty(Model::class, 'guarded'))->getValue($model);

        return $declared === ['*'] ? $model->getGuarded() : $declared;
    }

    /**
     * A `sort` list of the YAML replaces the default.
     *
     * @param  array<string, array<string, mixed>>  $specs
     * @param  list<string>|null  $paths
     * @return array<string, array<string, mixed>>
     */
    private static function flag(array $specs, string $flag, ?array $paths): array
    {
        if ($paths === null) {
            return $specs;
        }

        foreach ($specs as $name => $spec) {
            unset($specs[$name][$flag]);

            if (in_array($name, $paths, true)) {
                $specs[$name][$flag] = true;
            }

            foreach (array_keys($spec['fields'] ?? []) as $child) {
                if (in_array("{$name}.{$child}", $paths, true)) {
                    $specs[$name]['fields'][$child][$flag] = true;
                }
            }
        }

        return $specs;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function columnSpecs(ResourceDefinition $definition): array
    {
        $model = self::model($definition);
        $columns = self::columns($model);

        if ($model === null || $columns === []) {
            return [];
        }

        $timestamps = $model->usesTimestamps() ? [$model->getCreatedAtColumn(), $model->getUpdatedAtColumn()] : [];
        $skipped = [
            $model->getKeyName(),
            $definition->tenantColumn,
            self::deletedAtColumn($model),
            'custom_attributes',
            ...$model->getHidden(),
            ...$definition->internal,
        ];
        $guarded = self::guarded($model);
        $defaults = $model->getAttributes();
        $references = self::references($model);
        $specs = [];

        foreach ($columns as $column) {
            $name = (string) $column['name'];

            if (in_array($name, $skipped, true)) {
                continue;
            }

            $spec = self::columnSpec($model, $column, $references[$name] ?? null);

            if (in_array($name, $timestamps, true)) {
                $specs[$name] = ['type' => 'datetime', 'readOnly' => true, 'sortable' => true, ...(in_array($name, $definition->filterable, true) ? ['filterable' => true] : [])];

                continue;
            }

            if (in_array($name, $definition->writeOnly, true) || (SecretNames::matches($name) && ! in_array($name, $definition->readOnly, true))) {
                $spec['writeOnly'] = true;
            }

            if (in_array($name, $definition->createOnly, true)) {
                $spec['createOnly'] = true;
            } elseif (in_array($name, $definition->readOnly, true) || $guarded === ['*'] || in_array($name, $guarded, true)) {
                $spec['readOnly'] = true;
            }

            if ($spec['readOnly'] ?? false) {
                unset($spec['max']);
            } else {
                $spec[self::presence($column, array_key_exists($name, $defaults))] = true;
            }

            if (in_array($name, $definition->filterable, true)) {
                $spec['filterable'] = true;
            }

            if (! in_array($spec['type'], ['map', 'mixed'], true) && ! self::isLongText($column)) {
                $spec['sortable'] = true;
            }

            $specs[$name] = $spec;
        }

        return $specs;
    }

    /**
     * A NOT NULL column with a default may be left out, never emptied.
     *
     * @param  array<string, mixed>  $column
     * @return 'required'|'omittable'|'nullable'
     */
    private static function presence(array $column, bool $modelDefault): string
    {
        if ($column['nullable']) {
            return 'nullable';
        }

        return ($column['default'] ?? null) !== null || ($column['auto_increment'] ?? false) || $modelDefault ? 'omittable' : 'required';
    }

    private static function type(mixed $cast, string $dbType, string $typeName): string
    {
        $cast = is_string($cast) ? mb_strtolower($cast) : '';
        $castName = explode(':', $cast, 2)[0];
        $baseType = preg_split('/[\s(]/', mb_trim($dbType), 2)[0] ?? '';

        if (in_array($castName, self::ARRAY_CASTS, true)
            || ($castName === 'encrypted' && in_array(explode(':', $cast, 2)[1] ?? '', self::ARRAY_CASTS, true))
            || str_contains($cast, 'asarrayobject')
            || str_contains($cast, 'ascollection')
            || in_array($baseType, ['json', 'jsonb'], true)
            || in_array(mb_strtolower($typeName), ['json', 'jsonb'], true)) {
            return 'map';
        }

        $byCast = match ($castName) {
            'bool', 'boolean' => 'boolean',
            'date', 'immutable_date' => 'date',
            'datetime', 'immutable_datetime', 'timestamp' => 'datetime',
            'int', 'integer' => 'integer',
            'float', 'double', 'real', 'decimal' => 'number',
            default => null,
        };

        if ($byCast !== null) {
            return $byCast;
        }

        return match (ListColumnIntrospection::columnType($dbType)) {
            'bool' => 'boolean',
            'date' => 'date',
            'datetime' => 'datetime',
            'number' => in_array($baseType, ['decimal', 'numeric', 'float', 'float4', 'float8', 'double', 'real'], true) ? 'number' : 'integer',
            default => 'string',
        };
    }

    /**
     * @return list<string>|null
     */
    private static function enumValues(mixed $cast, string $declaredType): ?array
    {
        if (is_string($cast) && is_subclass_of($cast, BackedEnum::class)) {
            $values = array_map(fn(BackedEnum $case): int|string => $case->value, $cast::cases());

            return array_filter($values, is_string(...)) === $values ? $values : null;
        }

        if (preg_match('/^enum\s*\((.+)\)$/is', mb_trim($declaredType), $match) !== 1
            || preg_match_all("/'((?:[^'\\\\]|''|\\\\.)*)'/s", $match[1], $quoted) === 0) {
            return null;
        }

        return array_map(fn(string $value): string => stripslashes(str_replace("''", "'", $value)), $quoted[1]);
    }

    /**
     * @return array<string, string> column => resource key
     */
    private static function references(Model $model): array
    {
        try {
            $foreignKeys = $model->getConnection()->getSchemaBuilder()->getForeignKeys($model->getTable());
        } catch (QueryException) {
            return [];
        }

        $references = [];

        foreach ($foreignKeys as $foreignKey) {
            if (count($foreignKey['columns']) !== 1) {
                continue;
            }

            $definition = self::definitionOf($foreignKey['foreign_table']);

            if ($definition !== null) {
                $references[(string) $foreignKey['columns'][0]] = $definition->key;
            }
        }

        return $references;
    }

    private static function definitionOf(string $table): ?ResourceDefinition
    {
        if (self::$tables === null) {
            self::$tables = [];

            foreach (app(ResourceRegistry::class)->definitions() as $definition) {
                if ($definition->ownsModel && ($model = self::model($definition)) !== null) {
                    // Two resources answering for one table name none of them.
                    self::$tables[$model->getTable()] = isset(self::$tables[$model->getTable()]) ? false : $definition;
                }
            }
        }

        return (self::$tables[$table] ?? false) ?: null;
    }

    private static function model(ResourceDefinition $definition): ?Model
    {
        try {
            return new ($definition->model)();
        } catch (Error) {
            return null;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function columns(?Model $model): array
    {
        if ($model === null) {
            return [];
        }

        $key = $model->getConnectionName() . '|' . $model->getTable();

        if (isset(self::$columns[$key])) {
            return self::$columns[$key];
        }

        try {
            $columns = $model->getConnection()->getSchemaBuilder()->getColumns($model->getTable());
        } catch (QueryException) {
            return [];
        }

        return $columns === [] ? [] : self::$columns[$key] = $columns;
    }

    private static function deletedAtColumn(Model $model): string
    {
        return method_exists($model, 'getDeletedAtColumn') ? (string) $model->getDeletedAtColumn() : 'deleted_at';
    }

    /**
     * @param  array<string, mixed>  $column
     */
    private static function isLongText(array $column): bool
    {
        return in_array(mb_strtolower((string) ($column['type_name'] ?? '')), ['text', 'tinytext', 'mediumtext', 'longtext'], true);
    }
}
