<?php

declare(strict_types=1);

namespace Noerd\Resources\Definition;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Noerd\Resources\Operation;
use Noerd\Resources\Resource;
use Noerd\Resources\ResourceContext;

/**
 * Reads and checks the contract of a resource into a ResourceDefinition.
 *
 * @internal
 */
final class ResourceDefinitionLoader
{
    public const KEYS = [
        'plural', 'label', 'about', 'channels', 'operations', 'tenantColumn',
        'fields', 'internal', 'readOnly', 'createOnly', 'writeOnly', 'filterable', 'identifier', 'filters', 'sort',
        'hints',
    ];

    public const TABLE_FIELD_LISTS = ['internal', 'readOnly', 'createOnly', 'writeOnly', 'filterable'];

    /**
     * @param  array<string, mixed>  $data
     * @param  class-string<Resource>|string  $resource
     */
    public static function fromArray(string $key, array $data, string $file, string $resource, bool $fromScreens = false): ResourceDefinition
    {
        if (preg_match('/^[a-z][a-z0-9_]*$/', $key) !== 1) {
            throw InvalidResourceDefinitionException::at($file, 'key', 'is made of lower case letters, digits and underscores.');
        }

        foreach (array_keys($data) as $name) {
            if (! in_array($name, self::KEYS, true)) {
                throw InvalidResourceDefinitionException::at($file, (string) $name, 'is no key of a resource.');
            }
        }

        if (! is_a($resource, Resource::class, true)) {
            throw InvalidResourceDefinitionException::at($file, 'resource', "[{$resource}] is no resource class.");
        }

        $named = $resource::model();
        $model = self::eloquentModel($named)
            ?? throw InvalidResourceDefinitionException::at($file, 'resource', "[{$resource}] names [{$named}] as its model, which is no Eloquent model.");

        $channels = self::strings($data, 'channels', $file);
        if (($unknown = array_diff($channels, [ResourceContext::API, ResourceContext::MCP, ResourceContext::AGENT])) !== []) {
            throw InvalidResourceDefinitionException::at($file, 'channels', 'are api, mcp and agent, not ' . implode(', ', $unknown) . '.');
        }

        $operations = [];
        foreach (array_key_exists('operations', $data) ? self::strings($data, 'operations', $file) : array_column(Operation::cases(), 'value') as $operation) {
            $operations[] = Operation::tryFrom($operation) ?? throw InvalidResourceDefinitionException::at($file, 'operations', "[{$operation}] is no operation.");
        }

        $tenantColumn = array_key_exists('tenantColumn', $data) ? self::string($data, 'tenantColumn', $file) : 'tenant_id';

        if (! in_array($tenantColumn, ['tenant_id', null], true)) {
            throw InvalidResourceDefinitionException::at($file, 'tenantColumn', "is tenant_id (leave it out) or null for shared records, not {$tenantColumn}.");
        }

        $hints = $data['hints'] ?? [];
        if (! is_array($hints) || array_diff(array_keys($hints), array_column(Operation::cases(), 'value')) !== []) {
            throw InvalidResourceDefinitionException::at($file, 'hints', 'are keyed by operation.');
        }

        // `fields: false` states a resource without input fields.
        $declaresFields = array_key_exists('fields', $data);
        if ($declaresFields && $data['fields'] === false) {
            $data['fields'] = [];
        }

        foreach (self::TABLE_FIELD_LISTS as $list) {
            if ($declaresFields && array_key_exists($list, $data)) {
                throw InvalidResourceDefinitionException::at($file, $list, 'adjusts the fields read off the table: a resource with fields flags the field itself.');
            }
        }

        $definition = new ResourceDefinition(
            key: $key,
            plural: self::string($data, 'plural', $file, required: true),
            label: self::string($data, 'label', $file, required: true),
            resource: $resource,
            model: $model,
            file: $file,
            about: self::string($data, 'about', $file) ?? '',
            channels: $channels,
            operations: $operations,
            tenantColumn: $tenantColumn,
            ownsModel: $resource::ownsModel(),
            fields: $declaresFields ? self::fieldSpecs($data, 'fields', $file) : null,
            internal: self::strings($data, 'internal', $file),
            readOnly: self::strings($data, 'readOnly', $file),
            createOnly: self::strings($data, 'createOnly', $file),
            writeOnly: self::strings($data, 'writeOnly', $file),
            filterable: self::strings($data, 'filterable', $file),
            identifier: array_key_exists('identifier', $data) ? self::fieldSpecs($data, 'identifier', $file, allowEmpty: true) : null,
            filters: self::fieldSpecs($data, 'filters', $file),
            sort: array_key_exists('sort', $data) ? self::strings($data, 'sort', $file) : null,
            hints: array_map(fn(mixed $hint): string => is_string($hint) ? $hint : throw InvalidResourceDefinitionException::at($file, 'hints', 'are texts.'), $hints),
            actions: app(ResourceDirectory::class)->actionsOf($resource),
            fromScreens: $fromScreens,
        );

        // Fields read off the table are built lazily, so the boot never needs the database.
        try {
            if ($declaresFields) {
                $definition->fields();
            }
            $definition->identifierFields();
            $definition->filterFields();
        } catch (InvalidArgumentException $exception) {
            throw InvalidResourceDefinitionException::at($file, 'fields', $exception->getMessage());
        }

        return $definition;
    }

    /**
     * @return class-string<Model>|null
     */
    private static function eloquentModel(string $class): ?string
    {
        return is_a($class, Model::class, true) ? $class : null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function string(mixed $data, string $key, string $file, bool $required = false): ?string
    {
        $value = is_array($data) ? ($data[$key] ?? null) : null;

        if ($value === null) {
            return $required ? throw InvalidResourceDefinitionException::at($file, $key, 'is required.') : null;
        }

        return is_string($value) && $value !== '' ? $value : throw InvalidResourceDefinitionException::at($file, $key, 'is a text.');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    private static function strings(array $data, string $key, string $file): array
    {
        $value = $data[$key] ?? [];

        if (! is_array($value) || ! array_is_list($value)) {
            throw InvalidResourceDefinitionException::at($file, $key, 'is a list.');
        }

        foreach ($value as $item) {
            if (! is_string($item) || $item === '') {
                throw InvalidResourceDefinitionException::at($file, $key, 'holds texts only.');
            }
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, array<string, mixed>>
     */
    private static function fieldSpecs(array $data, string $key, string $file, bool $allowEmpty = false): array
    {
        $value = $data[$key] ?? [];

        if ($value === [] || $value === null) {
            return [];
        }

        if (! is_array($value) || array_is_list($value)) {
            throw InvalidResourceDefinitionException::at($file, $key, 'is a map of the fields by name.');
        }

        foreach ($value as $name => $spec) {
            if (! is_array($spec)) {
                throw InvalidResourceDefinitionException::at($file, "{$key}.{$name}", 'is a map.');
            }
        }

        return $value;
    }
}
