<?php

declare(strict_types=1);

namespace Noerd\Resources\Definition;

use Noerd\Helpers\LayoutFields;
use Noerd\Layout\FieldNames;
use Noerd\Resources\Resource;
use Noerd\Resources\ResourceGateway;
use Noerd\Resources\ResourceLayoutResolver;
use Noerd\Services\FieldTypeRegistryService;
use WeakMap;

/**
 * The fields of a resource its screens name besides the table columns; they are read-only unless a field type writes them.
 *
 * @internal
 */
final class ScreenFields
{
    /** The type of a field the detail shows, by the YAML type of the field. */
    private const DETAIL_TYPES = [
        'checkbox' => 'boolean',
        'toggle' => 'boolean',
        'number' => 'number',
        'currency' => 'number',
        'date' => 'date',
        'datetime' => 'datetime',
    ];

    /** The type of a field a list shows, by the type of the column. */
    private const COLUMN_TYPES = [
        'boolean' => 'boolean',
        'checkbox' => 'boolean',
        'number' => 'number',
        'currency' => 'number',
        'date' => 'date',
        'datetime' => 'datetime',
    ];

    /** @var WeakMap<ResourceDefinition, array<string, array<string, mixed>>>|null */
    private static ?WeakMap $specs = null;

    /**
     * The field specs the screens add to the columns, by name.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function specs(ResourceDefinition $definition): array
    {
        if (! $definition->fromScreens) {
            return [];
        }

        self::$specs ??= new WeakMap();

        if (isset(self::$specs[$definition])) {
            return self::$specs[$definition];
        }

        $columns = TableFields::columnNames($definition);

        // A table that does not exist yet (before the migrations ran) is asked again.
        if ($columns === []) {
            return [];
        }

        $resource = app($definition->resource);

        return self::$specs[$definition] = $resource instanceof Resource ? self::derive($resource, $columns) : [];
    }

    public static function forget(): void
    {
        self::$specs = null;
    }

    /**
     * @param  list<string>  $columns
     * @return array<string, array<string, mixed>>
     */
    private static function derive(Resource $resource, array $columns): array
    {
        $screens = ScreenContract::screensOf($resource);
        $detail = $screens['detail'];
        $specs = [];
        $takes = fn(string $name, array $taken): bool => ! isset($taken[$name]) && self::isScreenField($name, $columns);

        LayoutFields::walk(is_array($detail['fields'] ?? null) ? $detail['fields'] : [], function (array $field) use (&$specs, $takes): void {
            $name = FieldNames::of($field);

            if ($name !== null && $takes($name, $specs)) {
                $specs[$name] = self::detailSpec($field);
            }
        });

        foreach ($screens['lists'] as $list) {
            foreach (is_array($list['columns'] ?? null) ? $list['columns'] : [] as $column) {
                $name = is_array($column) && is_string($column['field'] ?? null) ? $column['field'] : null;

                if ($name !== null && $name !== 'action' && $takes($name, $specs)) {
                    $specs[$name] = self::readOnly(self::COLUMN_TYPES[is_string($column['type'] ?? null) ? $column['type'] : ''] ?? 'string');
                }
            }
        }

        foreach (ResourceLayoutResolver::conditioned($detail) as $name) {
            if ($takes($name, $specs)) {
                $specs[$name] = self::readOnly('mixed');
            }
        }

        return $specs;
    }

    /**
     * @param  list<string>  $columns
     */
    private static function isScreenField(string $name, array $columns): bool
    {
        return $name !== '' && ! in_array($name, ['id', ResourceGateway::VERSION], true)
            && ! str_contains($name, '.') && $name !== 'custom_attributes' && ! in_array($name, $columns, true);
    }

    /**
     * What the field type writes, else a read-only value of the type of the field.
     *
     * @param  array<string, mixed>  $field
     * @return array<string, mixed>
     */
    private static function detailSpec(array $field): array
    {
        $type = is_string($field['type'] ?? null) ? $field['type'] : 'text';
        $spec = app(FieldTypeRegistryService::class)->get($type)?->boundSpec($field)
            ?? self::readOnly(self::DETAIL_TYPES[$type] ?? 'string');

        if (is_string($field['helpText'] ?? null) && $field['helpText'] !== '' && ! isset($spec['description'])) {
            $spec['description'] = $field['helpText'];
        }

        return $spec;
    }

    /**
     * @return array{type: string, nullable: true, readOnly: true}
     */
    private static function readOnly(string $type): array
    {
        return ['type' => $type, 'nullable' => true, 'readOnly' => true];
    }
}
