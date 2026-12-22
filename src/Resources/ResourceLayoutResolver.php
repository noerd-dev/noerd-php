<?php

declare(strict_types=1);

namespace Noerd\Resources;

use Illuminate\Support\Arr;
use Noerd\Helpers\LayoutFields;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Helpers\StepName;
use Noerd\Layout\FieldNames;
use Noerd\Layout\FieldVisibility;
use Noerd\Layout\LayoutDefaults;

/**
 * Reads the form of a resource off its detail YAML, so it holds on every channel.
 *
 * @internal
 */
final class ResourceLayoutResolver
{
    /** @var array<string, true> the resources whose detailLayout() runs right now */
    private static array $running = [];

    /**
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    public static function scopes(array $config): array
    {
        $names = [];

        foreach ((array) ($config['scopes'] ?? []) as $scope) {
            $name = is_array($scope) ? ($scope['field'] ?? null) : $scope;

            if (is_string($name) && $name !== '') {
                $names[] = $name;
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * The scopes a list needs; a scope with `optional: true` narrows only while it is given.
     *
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    public static function requiredScopes(array $config): array
    {
        $optional = [];

        foreach ((array) ($config['scopes'] ?? []) as $scope) {
            if (is_array($scope) && ! empty($scope['optional']) && is_string($scope['field'] ?? null)) {
                $optional[] = $scope['field'];
            }
        }

        return array_values(array_diff(self::scopes($config), $optional));
    }

    /**
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    public static function actions(array $config): array
    {
        $names = [];

        foreach (is_array($config['actions'] ?? null) ? $config['actions'] : [] as $action) {
            if (($name = StepName::of($action)) !== null) {
                $names[] = $name;
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * The lookups a YAML names: its `lookups:` list and every `lookup:` of a value it reads.
     *
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    public static function lookups(array $config): array
    {
        $names = array_values(array_filter(is_array($config['lookups'] ?? null) ? $config['lookups'] : [], fn(mixed $name): bool => is_string($name) && $name !== ''));
        $collect = function (mixed $entry) use (&$names, &$collect): void {
            if (! is_array($entry)) {
                return;
            }

            if (is_string($entry['lookup'] ?? null) && $entry['lookup'] !== '') {
                $names[] = $entry['lookup'];
            }

            array_map($collect, $entry);
        };

        foreach ($config as $key => $value) {
            if ($key !== 'lookups') {
                $collect($value);
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * The fields the `showIf` / `showIfNot` conditions of the form read.
     *
     * @param  array<string, mixed>  $layout
     * @return list<string>
     */
    public static function conditioned(array $layout): array
    {
        $names = [];
        $collect = function (mixed $entry) use (&$names, &$collect): void {
            if (! is_array($entry)) {
                return;
            }

            if (($entry['type'] ?? null) === 'block') {
                array_map($collect, is_array($entry['fields'] ?? null) ? $entry['fields'] : []);
            }

            foreach (['showIf', 'showIfNot'] as $key) {
                $condition = $entry[$key] ?? null;
                $name = is_array($condition) ? ($condition['field'] ?? null) : $condition;

                if (is_string($name) && $name !== '') {
                    $names[] = $name;
                }
            }
        };

        foreach (['fields', 'actions', 'tabs', 'relations'] as $key) {
            foreach (is_array($layout[$key] ?? null) ? $layout[$key] : [] as $entry) {
                $collect($entry);
            }
        }

        return $names;
    }

    /**
     * The form as its YAML states it, whatever the record.
     */
    public function resolve(Resource $resource, ResourceContext $context): ResourceLayout
    {
        return $this->ofForm($context->layout ?? $this->load($resource, $context), []);
    }

    /**
     * The form of one record, or of a new one; a layout the screen handed over holds as it is.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    public function formFor(Resource $resource, ResourceContext $context, array $state, ?string $modelId): array
    {
        if ($context->layout !== null) {
            return $context->layout;
        }

        $layout = $this->load($resource, $context);
        $scopes = array_filter(Arr::only($state, self::scopes($layout)), fn(mixed $value): bool => $value !== null && $value !== '');

        return $layout === [] ? [] : $this->withRules($resource, $layout, $scopes, $modelId);
    }

    /**
     * A detailLayout() that reads its own resource gets the YAML itself, so it ends.
     *
     * @param  array<string, mixed>  $layout
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function withRules(Resource $resource, array $layout, array $query, ?string $modelId): array
    {
        if (isset(self::$running[$resource::class])) {
            return $layout;
        }

        self::$running[$resource::class] = true;

        try {
            return $resource->detailLayout($layout, $query, $modelId);
        } finally {
            unset(self::$running[$resource::class]);
        }
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public function resolveDialog(string $component, ResourceContext $context, array $state = []): ResourceLayout
    {
        return $this->ofForm(StaticConfigHelper::getDialogFields($component, channel: $context->channel), $state);
    }

    /**
     * What a form with bound field names asks of its values; a hidden field is checked but never required.
     *
     * @param  array<string, mixed>  $layout
     * @param  array<string, mixed>  $state
     */
    public function ofForm(array $layout, array $state): ResourceLayout
    {
        $fields = is_array($layout['fields'] ?? null) ? $layout['fields'] : [];
        $scopes = self::scopes($layout);
        $actions = self::actions($layout);
        $lookups = self::lookups($layout);
        $readOnly = ($layout['readOnly'] ?? false) === true;

        if ($fields === []) {
            return new ResourceLayout(scopes: $scopes, actions: $actions, exists: $layout !== [], lookups: $lookups, readOnly: $readOnly);
        }

        $collected = ['required' => [], 'readonly' => [], 'custom' => [], 'labels' => [], 'fields' => []];
        $hidden = $collected;

        $this->collect($fields, $state, $collected, $hidden);

        // The shown variant of a field wins over a hidden one of the same name.
        foreach (['custom', 'labels', 'fields'] as $part) {
            $collected[$part] += $hidden[$part];
        }

        $defaults = [];
        foreach (LayoutDefaults::resolve($fields) as $name => $value) {
            $defaults[$name] = $value;
        }

        $shown = self::shown($fields);
        $conditions = array_values(array_unique(array_diff(self::conditioned($layout), $shown, $scopes)));

        return new ResourceLayout(
            required: array_values(array_unique($collected['required'])),
            readonly: array_values(array_unique([...$collected['readonly'], ...self::readOnly($fields), ...self::onlyRead($conditions, $shown)])),
            defaults: $defaults,
            customAttributeFields: $collected['custom'],
            labels: $collected['labels'],
            fields: $collected['fields'],
            shown: $shown,
            scopes: $scopes,
            actions: $actions,
            exists: true,
            lookups: $lookups,
            readOnly: $readOnly,
            conditions: $conditions,
        );
    }

    /**
     * The conditions no field of the form writes, neither around nor inside a JSON column.
     *
     * @param  list<string>  $conditions
     * @param  list<string>  $shown
     * @return list<string>
     */
    private static function onlyRead(array $conditions, array $shown): array
    {
        return array_values(array_filter($conditions, fn(string $name): bool => $name !== 'id' && ! array_any(
            $shown,
            fn(string $field): bool => str_starts_with($field, $name . '.') || str_starts_with($name, $field . '.'),
        )));
    }

    /**
     * A hidden field stays protected: whatever hides it, no channel writes it.
     *
     * @param  array<int, mixed>  $fields
     * @return list<string>
     */
    private static function readOnly(array $fields): array
    {
        $names = [];

        LayoutFields::walk($fields, function (array $field) use (&$names): void {
            $name = FieldNames::of($field);

            if ($name !== null && ! empty($field['readOnly'])) {
                $names[] = $name;
            }
        });

        return $names;
    }

    /**
     * Every field a form shows: a condition hides a field, it does not take it away.
     *
     * @param  array<int, mixed>  $fields
     * @return list<string>
     */
    private static function shown(array $fields): array
    {
        $names = [];

        LayoutFields::walk($fields, function (array $field) use (&$names): void {
            $name = FieldNames::of($field);

            if ($name !== null) {
                $names[] = $name;
            }
        });

        return array_values(array_unique($names));
    }

    /**
     * @param  array{required: list<string>, readonly: list<string>, custom: array<string, array<string, mixed>>, labels: array<string, string>, fields: array<string, array<string, mixed>>}  $collected
     * @param  array<string, mixed>  $field
     */
    private static function keep(array &$collected, string $key, array $field): void
    {
        $label = is_string($field['label'] ?? null) && $field['label'] !== '' ? __($field['label']) : null;

        if (is_string($label)) {
            $collected['labels'][$key] = $label;
        }

        if (! empty($field['readOnly'])) {
            $collected['readonly'][] = $key;
        } elseif (! empty($field['required'])) {
            $collected['required'][] = $key;
        }

        if (str_starts_with($key, 'custom_attributes.')) {
            $collected['custom'][$key] = $field;
        }

        $collected['fields'][$key] = $field;
    }

    /**
     * @return array<string, mixed>
     */
    private function load(Resource $resource, ResourceContext $context): array
    {
        $component = $resource->detailYaml();

        return $component === null ? [] : StaticConfigHelper::getComponentFields($component, $resource->modelClass(), $context->channel);
    }

    /**
     * @param  array<int, mixed>  $fields
     * @param  array{required: list<string>, readonly: list<string>, custom: array<string, array<string, mixed>>, labels: array<string, string>, fields: array<string, array<string, mixed>>}  $collected
     * @param  array<string, mixed>  $state
     * @param  array{required: list<string>, readonly: list<string>, custom: array<string, array<string, mixed>>, labels: array<string, string>, fields: array<string, array<string, mixed>>}  $hidden
     */
    private function collect(array $fields, array $state, array &$collected, array &$hidden, bool $shown = true): void
    {
        foreach ($fields as $field) {
            if (! is_array($field)) {
                continue;
            }

            $visible = $shown && FieldVisibility::visibleOn($field, $state);

            if (($field['type'] ?? null) === 'block') {
                $this->collect(is_array($field['fields'] ?? null) ? $field['fields'] : [], $state, $collected, $hidden, $visible);

                continue;
            }

            $key = FieldNames::of($field);
            if ($key === null) {
                continue;
            }

            if ($visible) {
                self::keep($collected, $key, $field);
            } else {
                self::keep($hidden, $key, Arr::except($field, 'required'));
            }
        }
    }
}
