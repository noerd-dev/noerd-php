<?php

declare(strict_types=1);

namespace Noerd\Resources\Definition;

use Noerd\Helpers\LayoutFields;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Layout\FieldNames;
use Noerd\Layout\OptionSource;
use Noerd\Resources\Field;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceRegistry;
use Noerd\Services\FieldTypeRegistryService;
use Noerd\Services\PicklistRegistryService;
use Noerd\Services\RelationFieldRegistryService;
use Throwable;

/**
 * The input of an action, read off its dialog YAML on every channel.
 *
 * @internal
 */
final class DialogFields
{
    /** The type of a field by its YAML type, when its field type binds nothing. */
    private const TYPES = [
        'text' => 'string',
        'textarea' => 'string',
        'richText' => 'string',
        'markdown' => 'string',
        'phone' => 'string',
        'password' => 'string',
        'email' => 'string',
        'time' => 'string',
        'file' => 'string',
        'color' => 'string',
        'checkbox' => 'boolean',
        'toggle' => 'boolean',
        'number' => 'number',
        'currency' => 'number',
        'date' => 'date',
        'datetime' => 'datetime',
        'map' => 'map',
    ];

    /**
     * Every field the dialog shows, whatever its conditions.
     *
     * @return list<Field>
     */
    public static function forDialog(string $dialog, string $channel = ResourceContext::SCREEN): array
    {
        return self::of(self::config($dialog, $channel));
    }

    /**
     * @return list<mixed>
     */
    public static function config(string $dialog, string $channel = ResourceContext::SCREEN): array
    {
        $config = StaticConfigHelper::getDialogFields($dialog, channel: $channel);

        return is_array($config['fields'] ?? null) ? array_values($config['fields']) : [];
    }

    /**
     * With `$optional` nothing is required: the caller decides what a condition shows.
     *
     * @param  array<int|string, mixed>  $fields
     * @return list<Field>
     */
    public static function of(array $fields, bool $optional = false): array
    {
        return ResourceDefinition::buildFields(self::specs($fields, $optional));
    }

    /**
     * @param  array<int|string, mixed>  $fields
     * @return array<string, array<string, mixed>>
     */
    public static function specs(array $fields, bool $optional = false): array
    {
        $specs = [];
        $fields = array_values($fields);

        LayoutFields::walk($fields, function (array $field) use (&$specs, $optional): void {
            $name = FieldNames::of($field);

            if ($name === null || ! empty($field['readOnly'])) {
                return;
            }

            if (! isset($specs[$name])) {
                $specs[$name] = self::spec($field, $optional);
            }
        });

        return $specs;
    }

    /**
     * @param  array<string, mixed>  $field
     * @return array<string, mixed>
     */
    public static function spec(array $field, bool $optional = false): array
    {
        $type = is_string($field['type'] ?? null) ? $field['type'] : 'text';
        $spec = app(FieldTypeRegistryService::class)->get($type)?->boundSpec($field) ?? self::typeSpec($type, $field);
        unset($spec['readOnly'], $spec['createOnly'], $spec['writeOnly'], $spec['sortable'], $spec['filterable']);

        if (! $optional && ! empty($field['required'])) {
            $spec['required'] = true;
            unset($spec['nullable']);
        } else {
            unset($spec['required']);
            $spec['nullable'] = true;
        }

        $description = $field['description'] ?? $field['helpText'] ?? null;
        if (is_string($description) && $description !== '' && ! isset($spec['description'])) {
            $spec['description'] = $description;
        }

        return $spec;
    }

    /**
     * @param  array<string, mixed>  $field
     * @return array<string, mixed>
     */
    private static function typeSpec(string $type, array $field): array
    {
        if (in_array($type, ['select', 'radio'], true)) {
            return self::choiceSpec($field);
        }

        if (str_ends_with($type, 'Relation')) {
            return self::relationSpec($type);
        }

        $spec = ['type' => self::TYPES[$type] ?? 'mixed'];

        if ($type === 'email') {
            $spec['format'] = 'email';
        }

        return $spec;
    }

    /**
     * @param  array<string, mixed>  $field
     * @return array<string, mixed>
     */
    private static function choiceSpec(array $field): array
    {
        if (($field['allowOther'] ?? false) === true) {
            return ['type' => 'mixed'];
        }

        $picklist = OptionSource::picklist($field);

        if ($picklist !== null) {
            return app(PicklistRegistryService::class)->has($picklist) ? ['type' => 'mixed', 'options' => $picklist] : ['type' => 'mixed'];
        }

        $values = [];
        foreach (OptionSource::rows($field) ?? [] as $option) {
            $value = is_array($option) ? ($option['value'] ?? null) : $option;

            if (is_scalar($value) && (string) $value !== '') {
                $values[] = (string) $value;
            }
        }

        return $values === [] ? ['type' => 'mixed'] : ['type' => 'enum', 'values' => array_values(array_unique($values))];
    }

    /**
     * @return array<string, mixed>
     */
    private static function relationSpec(string $type): array
    {
        try {
            $model = app(RelationFieldRegistryService::class)->get($type)?->modelClass;
            $key = $model === null ? null : app(ResourceRegistry::class)->keyOfModel($model);
        } catch (Throwable) {
            $key = null;
        }

        return $key === null ? ['type' => 'mixed'] : ['type' => 'reference', 'resource' => $key];
    }
}
