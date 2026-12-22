<?php

declare(strict_types=1);

namespace Noerd\Lint;

use Noerd\Data\ListGroup;
use Noerd\Helpers\ComponentNaming;
use Noerd\Helpers\LayoutFields;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Layout\FieldNames;
use Noerd\Presenters\DetailPresenter;
use Noerd\Resources\Definition\ScreenFields;
use Noerd\Resources\Field;
use Noerd\Resources\ModelResource;
use Noerd\Resources\Resource;
use Noerd\Resources\ResourceGateway;
use Noerd\Resources\ResourceLayoutResolver;
use Noerd\Resources\ResourceRegistry;
use Noerd\Settings\Settings;
use Noerd\Settings\SettingsRegistry;
use ReflectionClass;
use ReflectionMethod;
use Throwable;

/**
 * Finds what the list and detail YAML of a resource name but the resource does not declare.
 *
 * @internal
 */
final class ResourceLayoutLinter
{
    public function __construct(
        private readonly ResourceRegistry $registry,
        private readonly SettingsRegistry $settings,
    ) {}

    /**
     * @return list<array{file: string, location: string, severity: string, message: string}>
     */
    public function lint(): array
    {
        $issues = [];

        foreach ($this->registry->all() as $resource) {
            foreach ($this->listPaths($resource->listYaml()) as $listPath) {
                $issues = [...$issues, ...$this->undeclaredColumns($resource, $listPath)];
            }

            $issues = [...$issues, ...$this->uncomputedScreenFields($resource)];

            foreach ($this->pathsOf('detail', $resource->detailYaml()) as $path) {
                $issues = [
                    ...$issues,
                    ...$this->undeclaredFields($resource, $path),
                    ...(self::overrides($resource, 'detailLayout') ? [] : $this->fieldsWithoutTab($path)),
                ];
            }
        }

        foreach ($this->settings->keys() as $key) {
            $settings = $this->settings->get($key);

            foreach ((new ReflectionMethod($settings, 'layout'))->class === Settings::class ? $this->pathsOf('settings', $settings->yaml()) : [] as $path) {
                $issues = [...$issues, ...$this->fieldsWithoutTab($path)];
            }
        }

        return $issues;
    }

    private static function overrides(Resource $resource, string $method): bool
    {
        return ! in_array((new ReflectionMethod($resource, $method))->getDeclaringClass()->getName(), [Resource::class, ModelResource::class], true);
    }

    /**
     * @return list<array{file: string, location: string, severity: string, message: string}>
     */
    private function undeclaredFields(Resource $resource, string $path): array
    {
        $declared = $this->declaredPaths($resource);
        $issues = [];
        $config = StaticConfigHelper::parseYamlFile($path);

        LayoutFields::walk(is_array($config['fields'] ?? null) ? $config['fields'] : [], function (array $field) use ($declared, $resource, $path, &$issues): void {
            $name = FieldNames::of($field);

            if ($name === null) {
                return;
            }

            $fieldPath = $name;

            if (! isset($field['formula']) && ResourceGateway::declares($declared, $fieldPath, $resource)) {
                return;
            }

            $issues[] = $this->undeclared($resource, $path, "fields[{$fieldPath}]", $fieldPath, 'form field');
        });

        foreach (array_unique(ResourceLayoutResolver::conditioned($config)) as $name) {
            if (! ResourceGateway::declares($declared, $name, $resource)) {
                $issues[] = [
                    'file' => $path,
                    'location' => 'showIf.' . $name,
                    'severity' => ConfigLinter::ERROR,
                    'message' => sprintf('A condition asks for [%s], which is no field of the resource [%s] — it reads as empty.', $name, $resource->key()),
                ];
            }
        }

        return [...$issues, ...$this->unknownScopes($resource, $path, $config, $declared)];
    }

    /**
     * Scopes naming nothing the records can be tied to; those of a contract read off the table are checked with it.
     *
     * @param  array<string, mixed>  $config
     * @param  list<string>  $known
     * @return list<array{file: string, location: string, severity: string, message: string}>
     */
    private function unknownScopes(Resource $resource, string $path, array $config, array $known): array
    {
        if (! $resource->hasDefinition() || $resource->definition()->derivesFields()) {
            return [];
        }

        return array_map(fn(string $scope): array => [
            'file' => $path,
            'location' => 'scopes.' . $scope,
            'severity' => ConfigLinter::ERROR,
            'message' => sprintf('The records of the resource [%s] cannot be tied to [%s]: declare the field in %s, filterable for a list, or remove the scope.', $resource->key(), $scope, $resource::class),
        ], array_values(array_diff(ResourceLayoutResolver::scopes($config), $known)));
    }

    /**
     * @return list<array{file: string, location: string, severity: string, message: string}>
     */
    private function fieldsWithoutTab(string $path): array
    {
        $config = StaticConfigHelper::parseYamlFile($path);
        $tabs = is_array($config['tabs'] ?? null) && $config['tabs'] !== [] ? array_column($config['tabs'], 'number') : [1];
        $issues = [];

        foreach (is_array($config['fields'] ?? null) ? $config['fields'] : [] as $index => $field) {
            $tab = is_array($field) ? ($field['tab'] ?? 1) : null;

            if ($tab !== null && ($field['show'] ?? true) !== false && ! in_array($tab, $tabs, true)) {
                $issues[] = [
                    'file' => $path,
                    'location' => 'fields[' . (FieldNames::of($field) ?? $index) . ']',
                    'severity' => ConfigLinter::ERROR,
                    'message' => sprintf('The field stands on tab %s, which `tabs:` does not have — it is not shown.', is_scalar($tab) ? $tab : '?'),
                ];
            }
        }

        return $issues;
    }

    /**
     * @return list<array{file: string, location: string, severity: string, message: string}>
     */
    private function undeclaredColumns(Resource $resource, string $path): array
    {
        $declared = $this->declaredPaths($resource);
        $filterable = array_map(fn(Field $field): string => $field->name, $resource->listFilters());
        $config = StaticConfigHelper::parseYamlFile($path);
        $issues = $this->unknownScopes($resource, $path, $config, $filterable);

        foreach (is_array($config['columns'] ?? null) ? $config['columns'] : [] as $column) {
            $field = is_array($column) ? ($column['field'] ?? null) : null;

            if (! is_string($field) || $field === 'action') {
                continue;
            }

            if (! isset($column['formula']) && ResourceGateway::declares($declared, $field, $resource)) {
                continue;
            }

            $issues[] = $this->undeclared($resource, $path, $field, $field, 'list column');
        }

        foreach (is_array($config['filters'] ?? null) ? $config['filters'] : [] as $filter) {
            $field = is_array($filter) ? ($filter['field'] ?? null) : null;

            if (is_string($field) && ! in_array($field, $filterable, true)) {
                $issues[] = [
                    'file' => $path,
                    'location' => 'filters.' . $field,
                    'severity' => ConfigLinter::ERROR,
                    'message' => sprintf(
                        'The resource [%s] cannot be filtered by [%s]: mark the field filterable() in %s or remove the filter.',
                        $resource->key(),
                        $field,
                        $resource::class,
                    ),
                ];
            }
        }

        $columns = array_column(array_filter(is_array($config['columns'] ?? null) ? $config['columns'] : [], is_array(...)), 'field');
        $group = ListGroup::of($config);

        foreach ($group === null ? [] : array_filter([$group->field, $group->heading, ...$group->sum]) as $field) {
            if (! in_array($field, $columns, true)) {
                $issues[] = ['file' => $path, 'location' => 'groupBy', 'severity' => ConfigLinter::ERROR, 'message' => "`groupBy:` names [{$field}], which is no column of the list: add it, with `show: false` when it is not drawn."];
            }
        }

        $written = [
            ...(is_string($config['reorder'] ?? null) ? ['reorder' => $config['reorder']] : []),
            ...array_column(array_filter(is_array($config['columns'] ?? null) ? $config['columns'] : [], fn(mixed $column): bool => is_array($column) && ($column['editable'] ?? false) === true), 'field', 'field'),
        ];
        $form = $written === [] || $resource->detailYaml() === null ? [] : StaticConfigHelper::getComponentFields($resource->detailYaml(), $resource->modelClass());
        $writable = $written === [] ? [] : app(DetailPresenter::class)->writableFields(is_array($form['fields'] ?? null) ? $form['fields'] : []);

        foreach ($written as $location => $field) {
            if (! in_array($field, $writable, true)) {
                $issues[] = ['file' => $path, 'location' => $location, 'severity' => ConfigLinter::ERROR, 'message' => "The list changes [{$field}], which the form does not write: add the field to the detail YAML, with `show: false` when it is not drawn."];
            }
        }

        foreach (is_array($config['searchableColumns'] ?? null) ? $config['searchableColumns'] : [] as $searched) {
            if (is_string($searched) && ! ResourceGateway::declares($declared, $searched, $resource)) {
                $issues[] = $this->undeclared($resource, $path, 'searchableColumns.' . $searched, $searched, 'searched column');
            }
        }

        return $issues;
    }

    /**
     * @return array{file: string, location: string, severity: string, message: string}
     */
    private function undeclared(Resource $resource, string $path, string $location, string $fieldPath, string $what): array
    {
        return [
            'file' => $path,
            'location' => $location,
            'severity' => ConfigLinter::ERROR,
            'message' => sprintf(
                'The resource [%s] declares no field [%s]: the %s is not rendered and no channel reads or writes it. Declare it in %s (or as a read-only field of an extension) or remove it from the YAML.',
                $resource->key(),
                $fieldPath,
                $what,
                $resource::class,
            ),
        ];
    }

    /**
     * @return list<string>
     */
    private function declaredPaths(Resource $resource): array
    {
        $fields = $resource->fields();

        foreach ($this->registry->allExtensionsOf($resource->key()) as $extension) {
            $fields = [...$fields, ...$extension->fields()];
        }

        $paths = ['id', ResourceGateway::VERSION, 'custom_attributes'];

        foreach ($fields as $field) {
            $paths[] = $field->name;

            foreach ($field->type() === 'object' ? $field->children() : [] as $child) {
                $paths[] = $field->name . '.' . $child->name;
            }
        }

        return $paths;
    }

    /**
     * @return list<string>
     */
    private function listPaths(?string $component): array
    {
        $paths = $this->pathsOf('list', $component);

        return $paths === [] ? [] : [...$paths, ...(glob(dirname($paths[0]) . '/' . basename($paths[0], '.yml') . '--*.yml') ?: [])];
    }

    /**
     * @param  'list'|'detail'|'settings'  $viewType
     * @return list<string>
     */
    private function pathsOf(string $viewType, ?string $component): array
    {
        $app = $component === null ? null : ComponentNaming::ownerApp($component);
        $path = $app === null ? null : StaticConfigHelper::resolveConfigPath($app, $viewType, $component);

        return $path === null ? [] : [$path];
    }

    /**
     * Screen fields nothing computes read as null on every channel, most likely a typo.
     *
     * @return list<array{file: string, location: string, severity: string, message: string}>
     */
    private function uncomputedScreenFields(Resource $resource): array
    {
        if (! $resource->hasDefinition() || ! $resource->definition()->fromScreens || ! $resource->definition()->derivesFields()) {
            return [];
        }

        $computesItself = self::overrides($resource, 'currentValue') || self::overrides($resource, 'values');
        $model = $resource->modelClass();
        $instance = new $model();
        $extended = [];

        foreach ($this->registry->allExtensionsOf($resource->key()) as $extension) {
            try {
                foreach ($extension->fields() as $field) {
                    $extended[] = $field->name;
                }
            } catch (Throwable) {
            }
        }

        $issues = [];

        foreach (ScreenFields::specs($resource->definition()) as $name => $spec) {
            if (($spec['readOnly'] ?? false) !== true || $computesItself || in_array($name, $extended, true)
                || $instance->hasGetMutator($name) || $instance->hasAttributeMutator($name)) {
                continue;
            }

            $issues[] = [
                'file' => (string) (new ReflectionClass($resource))->getFileName(),
                'location' => $name,
                'severity' => ConfigLinter::WARNING,
                'message' => sprintf(
                    'The screens of the resource [%s] name [%s], which is no column of its table, and nothing computes it: neither an accessor of %s nor currentValue() of the resource class. Every channel reads it as null — fix the name, or compute the value.',
                    $resource->key(),
                    $name,
                    $model,
                ),
            ];
        }

        return $issues;
    }
}
