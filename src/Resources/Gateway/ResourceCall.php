<?php

declare(strict_types=1);

namespace Noerd\Resources\Gateway;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Noerd\Contracts\CustomAttributeDefinitionsContract;
use Noerd\Data\CustomAttributeField;
use Noerd\Data\ListGroup;
use Noerd\Data\RelationFormDefinition;
use Noerd\Exceptions\StepNotOfferedException;
use Noerd\Helpers\QuickMenuConfig;
use Noerd\Helpers\SchemaColumnCache;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Layout\FieldRules;
use Noerd\Layout\ListFilter;
use Noerd\Layout\RelationFormSync;
use Noerd\Resources\Field;
use Noerd\Resources\Operation;
use Noerd\Resources\Resource;
use Noerd\Resources\ResourceAction;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceExtension;
use Noerd\Resources\ResourceGateway;
use Noerd\Resources\ResourceLayout;
use Noerd\Resources\ResourceLayoutResolver;
use Noerd\Resources\ResourceList;
use Noerd\Resources\ResourceListResolver;
use Noerd\Resources\ResourceLookup;
use Noerd\Resources\ResourceRegistry;
use WeakMap;

/**
 * One gateway call: the resource, the user and the type in the call's tenant, each answer computed once.
 *
 * @internal the gateway creates one per call
 */
final class ResourceCall
{
    /** @var list<ResourceExtension>|null */
    private ?array $extensions = null;

    /** @var list<Field>|null */
    private ?array $declaredFields = null;

    /** @var list<string>|null */
    private ?array $declaredPaths = null;

    /** @var array<string, string>|null */
    private ?array $columnFilterTypes = null;

    /** @var list<string>|null */
    private ?array $sortColumns = null;

    /** @var list<ResourceAction>|null */
    private ?array $actions = null;

    /** @var array<string, RelationFormDefinition>|null */
    private ?array $relationForms = null;

    /** @var list<CustomAttributeField>|null */
    private ?array $customAttributeFields = null;

    /** @var array<string, array<string, mixed>>|null */
    private ?array $tableColumns = null;

    private ?bool $customAttributes = null;

    /** @var array<string, array<string, mixed>> the forms of the call by the id of their record */
    private array $forms = [];

    /** @var array<string, ResourceList> */
    private array $lists = [];

    /** @var WeakMap<ResourceLayout, array<string, list<Field>>> */
    private WeakMap $writableRelationColumns;

    /** @var array<string, bool> relation => whether the user may read its record */
    private array $readableRelations = [];

    public function __construct(
        public readonly Resource $resource,
        public readonly ResourceContext $context,
        private readonly ResourceRegistry $registry,
        private readonly ResourceLayoutResolver $layoutResolver,
        private readonly ResourceListResolver $listResolver,
    ) {
        $this->writableRelationColumns = new WeakMap();
    }

    public static function filterType(Field $field): string
    {
        return match ($field->type()) {
            'integer', 'number', 'reference' => 'number',
            'boolean' => 'bool',
            'date' => 'date',
            'datetime' => 'datetime',
            'enum' => 'badge',
            default => 'text',
        };
    }

    public function type(): string
    {
        return $this->resource->key();
    }

    public function tenantId(): int
    {
        return $this->context->tenantId;
    }

    /**
     * Whether the channel is open and the person may use a screen that offers it.
     */
    public function reaches(Operation|ResourceAction|null $what = null): bool
    {
        return $this->resource->reachableBy($this->context, $what);
    }

    public function offers(Operation $operation): bool
    {
        return $this->resource->offersOn($operation, $this->context);
    }

    /**
     * Whether the call reaches the resource and the person holds the permission.
     */
    public function permits(Operation $operation): bool
    {
        return $this->reaches($operation) && $this->resource->permittedFor($operation, $this->context);
    }

    /**
     * Whether the screens let the person in and they hold the action's permission.
     */
    public function permitsAction(ResourceAction $action): bool
    {
        return $this->resource->permitsAction($action, $this->context);
    }

    /**
     * @return list<ResourceExtension>
     */
    public function extensions(): array
    {
        return $this->extensions ??= $this->registry->extensionsOf($this->type());
    }

    /**
     * An extension's field wins over the resource's field of the same name.
     *
     * @return list<Field>
     */
    public function declaredFields(): array
    {
        if ($this->declaredFields !== null) {
            return $this->declaredFields;
        }

        $fields = [];

        foreach ($this->resource->fields() as $field) {
            $fields[$field->name] = $field;
        }

        foreach ($this->extensions() as $extension) {
            foreach ($extension->fields() as $field) {
                $fields[$field->name] = $field;
            }
        }

        return $this->declaredFields = array_values($fields);
    }

    /**
     * @return list<string>
     */
    public function declaredPaths(): array
    {
        if ($this->declaredPaths !== null) {
            return $this->declaredPaths;
        }

        $paths = ['id', ResourceGateway::VERSION];

        foreach ($this->declaredFields() as $field) {
            $paths[] = $field->name;

            foreach ($field->type() === 'object' ? $field->children() : [] as $child) {
                $paths[] = $field->name . '.' . $child->name;
            }
        }

        if ($this->hasCustomAttributes()) {
            $paths[] = 'custom_attributes';
        }

        return $this->declaredPaths = array_values(array_unique($paths));
    }

    /**
     * @return array<string, string> path => filter type (text, number, bool, date, datetime, badge)
     */
    public function columnFilterTypes(): array
    {
        if ($this->columnFilterTypes !== null) {
            return $this->columnFilterTypes;
        }

        $table = $this->resource->newQuery()->getModel()->getTable();
        $types = [];

        foreach ($this->resource->fields() as $field) {
            if ($field->isWriteOnly()) {
                continue;
            }

            if (str_starts_with($field->name, 'custom_attributes.') || SchemaColumnCache::hasColumn($table, $field->name)) {
                $types[$field->name] = self::filterType($field);
            }
        }

        foreach ($this->customAttributeFields() as $definition) {
            $types['custom_attributes.' . $definition->key] ??= match ($definition->type) {
                'number', 'currency' => 'number',
                'checkbox' => 'bool',
                'date' => 'date',
                'select' => 'badge',
                default => 'text',
            };
        }

        return $this->columnFilterTypes = $types;
    }

    /**
     * What no list sorts by, no channel sorts by.
     *
     * @return list<string>
     */
    public function sortColumns(?string $view = null): array
    {
        if ($this->sortColumns === null) {
            $columns = $this->resource->sortColumns();

            foreach ($this->extensions() as $extension) {
                $columns = [...$columns, ...Resource::flaggedPaths($extension->fields(), fn(Field $field): bool => $field->isSortable())];
            }

            $this->sortColumns = array_values(array_unique($columns));
        }

        $list = $this->list($view);

        return array_values(array_filter($this->sortColumns, fn(string $column): bool => $list->sortsBy($column)));
    }

    /**
     * What no list filters by, no channel filters by.
     *
     * @return list<Field>
     */
    public function listFilters(?string $view = null): array
    {
        $list = $this->list($view);

        return array_values(array_map(
            fn(Field $field): Field => match ($list->ranges[$field->name] ?? null) {
                ListFilter::KIND_YEARS => Field::integer($field->name)->nullable()->filterable()->description('A year, e.g. ' . now()->year . '.'),
                null => $field,
                default => $field->description(mb_trim(($field->describe()['description'] ?? '') . ' Or one of: ' . implode(', ', ListFilter::DATE_PRESETS) . '.')),
            },
            array_filter($this->resource->listFilters(), fn(Field $field): bool => $list->filtersBy($field->name)),
        ));
    }

    /**
     * An action no screen offers runs on no channel.
     *
     * @return list<ResourceAction>
     */
    public function actions(): array
    {
        if ($this->actions !== null) {
            return $this->actions;
        }

        $offered = $this->screenActions();

        return $this->actions = array_values(array_filter($this->resource->actions(), fn(ResourceAction $action): bool => in_array($action->name, $offered, true)
            && $action->runsOn($this->context->channel)
            && ($action->dialog === null || StaticConfigHelper::opensOn('dialog', $action->dialog, $this->context->channel) !== false)));
    }

    /**
     * @return list<string>
     */
    public function screenActions(): array
    {
        $names = [...$this->layoutResolver->resolve($this->resource, $this->context)->actions, ...QuickMenuConfig::actionsOf($this->type(), $this->context->channel)];

        if ($this->context->list !== null) {
            return array_values(array_unique([...$names, ...$this->list()->actions]));
        }

        foreach (array_keys($this->listResolver->views($this->resource, $this->context)) ?: [ResourceListResolver::DEFAULT_VIEW] as $view) {
            $names = [...$names, ...$this->list((string) $view)->actions];
        }

        return array_values(array_unique($names));
    }

    /**
     * A lookup no screen names runs on no channel, and none runs on the REST API.
     *
     * @return list<ResourceLookup>
     */
    public function lookups(): array
    {
        if (! ResourceContext::runsSteps($this->context->channel)) {
            return [];
        }

        $offered = $this->screenLookups();

        return array_values(array_filter($this->resource->lookups(), fn(ResourceLookup $lookup): bool => in_array($lookup->name, $offered, true)));
    }

    /**
     * @return list<string>
     */
    public function screenLookups(): array
    {
        $names = $this->layoutResolver->resolve($this->resource, $this->context)->lookups;

        if ($this->context->list !== null) {
            return array_values(array_unique([...$names, ...$this->list()->lookups]));
        }

        foreach (array_keys($this->listResolver->views($this->resource, $this->context)) ?: [ResourceListResolver::DEFAULT_VIEW] as $view) {
            $names = [...$names, ...$this->list((string) $view)->lookups];
        }

        return array_values(array_unique($names));
    }

    public function lookup(string $name): ResourceLookup
    {
        foreach ($this->lookups() as $lookup) {
            if ($lookup->name === $name) {
                return $lookup;
            }
        }

        throw new StepNotOfferedException("The resource [{$this->type()}] offers no lookup [{$name}].");
    }

    /**
     * @return list<string>
     */
    public function unknownScreenLookups(): array
    {
        return array_values(array_diff($this->screenLookups(), array_map(fn(ResourceLookup $lookup): string => $lookup->name, $this->resource->lookups())));
    }

    /**
     * @return list<string>
     */
    public function unknownScreenActions(): array
    {
        return array_values(array_diff($this->screenActions(), array_map(fn(ResourceAction $action): string => $action->name, $this->resource->actions())));
    }

    public function action(string $name): ResourceAction
    {
        foreach ($this->actions() as $action) {
            if ($action->name === $name) {
                return $action;
            }
        }

        throw new StepNotOfferedException("The resource [{$this->type()}] has no action [{$name}].");
    }

    /**
     * @return list<CustomAttributeField>
     */
    public function customAttributeFields(): array
    {
        if ($this->customAttributeFields !== null) {
            return $this->customAttributeFields;
        }

        return $this->customAttributeFields = $this->hasCustomAttributes()
            ? array_values(app(CustomAttributeDefinitionsContract::class)->fieldsFor($this->resource->modelClass()))
            : [];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function tableColumns(): array
    {
        if ($this->tableColumns !== null) {
            return $this->tableColumns;
        }

        $modelClass = $this->resource->modelClass();

        try {
            return $this->tableColumns = SchemaColumnCache::columns(($model = new $modelClass())->getTable(), $model->getConnectionName());
        } catch (QueryException) {
            return $this->tableColumns = [];
        }
    }

    /**
     * @return array<string, RelationFormDefinition> form key => definition
     */
    public function relationForms(): array
    {
        return $this->relationForms ??= RelationFormSync::forms($this->resource->modelClass());
    }

    /**
     * The form of the record, null for a new one: the layout a screen handed over, else the YAML with detailLayout().
     *
     * @param  array<string, mixed>  $state
     */
    public function layout(array $state = [], ?Model $record = null): ResourceLayout
    {
        $modelId = $record === null ? null : (string) $record->getKey();
        $form = $this->forms[$modelId ?? ''] ??= $this->layoutResolver->formFor($this->resource, $this->context, $record === null ? $state : [...$record->attributesToArray(), ...$state], $modelId);

        return $this->layoutResolver->ofForm($form, $state);
    }

    public function list(?string $view = null): ResourceList
    {
        $key = $view === null || $view === '' ? ResourceListResolver::DEFAULT_VIEW : $view;

        return $this->lists[$key] ??= $this->resolveList($view, $key);
    }

    /**
     * @return array<string, array{title: string, search: list<string>, columns: list<string>|null}>
     */
    public function listViews(): array
    {
        $views = [];

        foreach ($this->listResolver->views($this->resource, $this->context) as $key => $title) {
            $list = $this->list($key);
            $views[$key] = ['title' => $title, 'search' => $list->searchColumns, 'columns' => $list->columns];
        }

        return $views;
    }

    /**
     * @return list<string>
     */
    public function listColumnPaths(): array
    {
        return array_values(array_filter(array_map(
            fn(mixed $column): mixed => is_array($column) ? ($column['field'] ?? null) : null,
            (array) ($this->context->list['columns'] ?? []),
        ), 'is_string'));
    }

    /**
     * The one check behind reading, searching and filtering a related column.
     */
    public function mayReadRelation(string $path): bool
    {
        $field = $this->resource->relationField($path);

        if ($field === null || $field->isWriteOnly()) {
            return false;
        }

        $relation = explode('.', $path, 2)[0];

        return $this->readableRelations[$relation] ??= ($owner = $this->resource->relationOwner($relation)) === null
            || $owner->permittedFor(Operation::Get, $this->context);
    }

    /**
     * Only columns the list shows, so a caller cannot probe values it hides.
     *
     * @return array<string, string> path => filter type
     */
    public function columnFilters(?string $view = null): array
    {
        $types = $this->columnFilterTypes();
        $filters = [];

        foreach ($this->list($view)->shown as $path) {
            $type = $types[$path] ?? ($this->mayReadRelation($path) ? self::filterType($this->resource->relationField($path)) : null);

            if ($type !== null) {
                $filters[$path] = $type;
            }
        }

        return $filters;
    }

    /**
     * @param  list<mixed>  $names
     * @return list<string>
     */
    public function relationPaths(array $names): array
    {
        return array_values(array_unique(array_filter(
            $names,
            fn(mixed $name): bool => is_string($name) && $this->resource->relationColumnOf($name) !== null,
        )));
    }

    /**
     * A relation path without a relation form is read-only.
     *
     * @return array<string, list<Field>>
     */
    public function writableRelationColumns(ResourceLayout $layout): array
    {
        if (isset($this->writableRelationColumns[$layout])) {
            return $this->writableRelationColumns[$layout];
        }

        $forms = $this->relationForms();
        $writable = [];

        foreach (array_keys($layout->fields) as $name) {
            $relationColumn = $this->resource->relationColumnOf((string) $name);

            if ($relationColumn === null || ! isset($forms[$relationColumn[0]]) || $layout->isReadonly((string) $name)) {
                continue;
            }

            [$relation, $column] = $relationColumn;
            $allowed = $forms[$relation]->fields;

            if ($allowed !== [] && ! in_array($column, $allowed, true)) {
                continue;
            }

            $field = $this->resource->relationField((string) $name);
            if ($field !== null && ! $field->isReadOnly()) {
                $writable[$relation][] = $field->optional();
            }
        }

        return $this->writableRelationColumns[$layout] = $writable;
    }

    /**
     * A field no form shows is written by no channel; one only a condition reads is there as read-only.
     *
     * @return list<Field>
     */
    public function inputFields(ResourceLayout $layout, ?Model $record = null, bool $creating = true): array
    {
        $creating = $creating && $record === null;
        $fields = array_values(array_filter(
            $this->declaredFields(),
            fn(Field $field): bool => $layout->offers($field->name, $creating) || in_array($field->name, $layout->conditions, true),
        ));

        foreach ($this->writableRelationColumns($layout) as $relation => $columns) {
            $fields[] = Field::object($relation, $columns)->nullable();
        }

        $declared = [];
        foreach ($fields as $field) {
            $declared += $field->validationRules(true);
        }

        foreach ($layout->conditions as $name) {
            if (str_contains($name, '.') && $layout->isReadonly($name) && $this->resource->relationColumnOf($name) === null) {
                $fields[] = Field::mixed($name)->nullable()->readOnly();
                $declared[$name] = [];
            }
        }

        if (! $this->hasCustomAttributes()) {
            return $fields;
        }

        foreach ($this->customAttributeFields() as $definition) {
            $name = 'custom_attributes.' . $definition->key;

            if (isset($declared[$name]) || ! $layout->offers($name)) {
                continue;
            }

            $field = Field::mixed($name)->rules(array_slice($definition->rules(true), 2));
            $fields[] = $definition->required ? $field->required() : $field;
            $declared[$name] = [];
        }

        foreach ($layout->customAttributeFields as $name => $layoutField) {
            if (isset($declared[$name])) {
                continue;
            }

            $stored = $record instanceof Model ? $this->resource->currentValue($record, $name) : null;
            $rules = array_values(array_filter(
                FieldRules::for($layoutField, [], $stored),
                fn(mixed $rule): bool => ! in_array($rule, ['required', 'nullable'], true),
            ));

            $fields[] = Field::mixed($name)->rules($rules);
        }

        return $fields;
    }

    /**
     * What a client may send. No stored record is known here, so on an update the YAML decides before the form of a new one.
     *
     * @return list<Field>
     */
    public function writableFields(bool $creating): array
    {
        $layouts = $creating ? [$this->layout()] : [$this->layoutResolver->resolve($this->resource, $this->context), $this->layout()];
        $fields = [];

        foreach ($layouts as $layout) {
            foreach ($this->inputFields($layout, creating: $creating) as $field) {
                $fields += [$field->name => $this->mayWrite($layout, $field, $creating) ? $field : null];
            }
        }

        return array_values(array_filter($fields));
    }

    /**
     * A JSON column the form shows by its keys is locked with the last of them.
     */
    private function mayWrite(ResourceLayout $layout, Field $field, bool $creating): bool
    {
        if ($field->isReadOnly() || $layout->isReadonly($field->name) || (! $creating && ($field->isCreateOnly() || $layout->readOnly))) {
            return false;
        }

        $keys = array_filter($layout->shown, fn(string $name): bool => str_starts_with($name, $field->name . '.'));

        return $keys === [] || in_array($field->name, $layout->shown, true) || ! array_all($keys, $layout->isReadonly(...));
    }

    private function hasCustomAttributes(): bool
    {
        if ($this->customAttributes !== null) {
            return $this->customAttributes;
        }

        $modelClass = $this->resource->modelClass();

        return $this->customAttributes = (new $modelClass())->hasCast('custom_attributes');
    }

    private function resolveList(?string $view, string $key): ResourceList
    {
        $resource = $this->resource;
        $config = $this->listResolver->config($resource, $this->context, $view);

        if ($view === null || $view === '') {
            $key = $this->context->list !== null ? $key : ResourceListResolver::defaultView($this->listResolver->views($resource, $this->context));
        }

        $restricted = array_values(array_filter((array) ($config['searchableColumns'] ?? []), 'is_string'));
        $listed = array_values(array_filter(array_map(
            fn(mixed $column): mixed => is_array($column) ? ($column['field'] ?? null) : null,
            is_array($config['columns'] ?? null) ? $config['columns'] : [],
        ), 'is_string'));

        if ($restricted === []) {
            $search = [...$resource->defaultSearchColumns(), ...array_filter(
                $this->relationPaths($listed),
                fn(string $path): bool => in_array($resource->relationField($path)?->type(), ['string', 'enum'], true) && $this->mayReadRelation($path),
            )];
        } else {
            $stored = $this->columnFilterTypes();
            $search = array_values(array_filter($restricted, fn(string $path): bool => isset($stored[$path]) || $this->mayReadRelation($path)));
        }

        $columns = null;

        if ($this->context->list === null && $this->context->channel !== ResourceContext::SCREEN && is_array($config['columns'] ?? null)) {
            $declared = $this->declaredPaths();
            $columns = [];

            foreach ($config['columns'] as $column) {
                $field = is_array($column) ? ($column['field'] ?? null) : null;

                if (is_string($field) && $field !== 'id' && ResourceGateway::declares($declared, $field, $resource) && ! in_array($field, $columns, true)) {
                    $columns[] = $field;
                }
            }
        }

        [$defaultSort, $defaultDirection] = ResourceList::sortingOf($config ?? []);

        return new ResourceList(
            $search,
            $columns,
            $key,
            $listed,
            ResourceList::filtersOf($config ?? []),
            ResourceLayoutResolver::scopes($config ?? []),
            ResourceList::actionsOf($config ?? []),
            $defaultSort,
            ResourceLayoutResolver::requiredScopes($config ?? []),
            ResourceLayoutResolver::lookups($config ?? []),
            group: ListGroup::of($config ?? []),
            reorder: is_string($config['reorder'] ?? null) ? $config['reorder'] : null,
            defaultDirection: $defaultDirection,
            ranges: ResourceList::rangesOf($config ?? []),
        );
    }
}
