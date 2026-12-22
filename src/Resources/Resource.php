<?php

declare(strict_types=1);

namespace Noerd\Resources;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Str;
use LogicException;
use Noerd\Data\RelationFormDefinition;
use Noerd\Data\ScreenAccess;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\PackageYaml;
use Noerd\Helpers\SchemaColumnCache;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Helpers\TenantHelper;
use Noerd\Layout\ColumnFilterParser;
use Noerd\Layout\ListCellFormatter;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Resources\Definition\ResourceDefinition;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Resources\Definition\TableFields;
use Noerd\Services\RequestStateService;
use Noerd\Services\ResourceContextService;
use Noerd\Services\ScreenAccessService;
use Noerd\Traits\BelongsToTenant;
use Noerd\Traits\NoerdModel;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionUnionType;
use Throwable;

/**
 * A record type as every channel sees it: its contract, its fields and how it is read and written.
 */
abstract class Resource
{
    /** Column types that never name a record. */
    private const UNTITLED_COLUMN_TYPES = ['date', 'datetime', 'time', 'currency', 'number', 'badge', 'relationBadge', 'bool', 'boolCheck', 'preview'];

    /**
     * @var array<class-string<Model>, list<string>>
     */
    private const UNOWNED_RELATED_COLUMNS = [
        NoerdUser::class => ['name'],
        NoerdTenant::class => ['name'],
    ];

    /** The list YAML when it is not named after the model; false for none. */
    protected string|false|null $listYaml = null;

    /** The detail YAML when it is not named after the model; false for none. */
    protected string|false|null $detailYaml = null;

    private ?ResourceDefinition $definition = null;

    /** @var array<string, Field|null> */
    private array $relationFields = [];

    /** @var array<string, Resource|null> */
    private array $relationOwners = [];

    /**
     * @return class-string<Model>
     */
    abstract public static function model(): string;

    /**
     * Read the given fields off a record into the read shape.
     *
     * @param  list<Field>  $fields
     * @param  callable(Model, string): mixed  $read
     * @return array<string, mixed>
     */
    public static function readFields(array $fields, Model $record, callable $read): array
    {
        $values = [];

        foreach ($fields as $field) {
            if ($field->type() === 'object') {
                $object = [];
                foreach ($field->children() as $child) {
                    $object[$child->name] = $child->isWriteOnly() ? null : $child->readValue($read($record, $field->name . '.' . $child->name));
                }

                data_set($values, $field->name, $object);

                continue;
            }

            data_set($values, $field->name, $field->isWriteOnly() ? null : $field->readValue($read($record, $field->name)));
        }

        return $values;
    }

    /**
     * The paths of the fields (and children of object fields) a flag marks.
     *
     * @param  list<Field>  $fields
     * @param  Closure(Field): bool  $flagged
     * @return list<string>
     */
    public static function flaggedPaths(array $fields, Closure $flagged): array
    {
        $paths = [];

        foreach ($fields as $field) {
            if ($flagged($field)) {
                $paths[] = $field->name;
            }

            if ($field->type() === 'object') {
                foreach ($field->children() as $child) {
                    if ($flagged($child)) {
                        $paths[] = $field->name . '.' . $child->name;
                    }
                }
            }
        }

        return $paths;
    }

    /**
     * Whether this type answers for its model when several types share it.
     */
    public static function ownsModel(): bool
    {
        return true;
    }

    /**
     * What the class declares beyond its screens.
     *
     * @return array<string, mixed>
     */
    public static function contract(): array
    {
        return [];
    }

    /**
     * The records the signed-in person may list, narrowed like an Eloquent query — every read through the gateway.
     */
    final public static function query(): ResourceQuery
    {
        return new ResourceQuery(self::resourceKey(), self::callContext());
    }

    final public static function where(string $field, mixed $operator, mixed $value = null): ResourceQuery
    {
        return static::query()->where(...func_get_args());
    }

    final public static function search(string $term): ResourceQuery
    {
        return static::query()->search($term);
    }

    /**
     * Null for a record that does not exist or is another tenant's; a record the person may not read is refused.
     */
    final public static function find(int|string $id): ?Record
    {
        try {
            return static::findOrFail($id);
        } catch (ModelNotFoundException) {
            return null;
        }
    }

    /**
     * @throws ModelNotFoundException
     */
    final public static function findOrFail(int|string $id): Record
    {
        $type = self::resourceKey();
        $context = self::callContext();

        return Record::read($type, $context, app(ResourceGateway::class)->get($type, $context, $id));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    final public static function create(array $data): Record
    {
        $type = self::resourceKey();
        $context = self::callContext();

        [$model, $values] = app(ResourceGateway::class)->createAndShape($type, $context, $data);

        return new Record($type, $context, $model, $values);
    }

    final public static function destroy(int|string ...$ids): void
    {
        $type = self::resourceKey();
        $context = self::callContext();

        foreach ($ids as $id) {
            app(ResourceGateway::class)->delete($type, $context, $id);
        }
    }

    /**
     * Runs an action or a dialog of the type, on the record when one is named.
     *
     * @param  array<string, mixed>  $data
     */
    final public static function act(string $action, int|string|null $id = null, array $data = []): Answer
    {
        return app(ResourceGateway::class)->act(self::resourceKey(), $action, self::callContext(), $id, $data);
    }

    /**
     * The relation and column of a path into one related record, or null.
     *
     * @internal
     *
     * @return array{0: string, 1: string}|null
     */
    final public function relationColumnOf(string $path): ?array
    {
        $field = $this->relationField($path);

        return $field === null ? null : explode('.', $path, 2);
    }

    /**
     * The field a relation path names on the related record, or null.
     *
     * @internal
     */
    final public function relationField(string $path): ?Field
    {
        if (! str_contains($path, '.') || str_starts_with($path, 'custom_attributes.')) {
            return null;
        }

        if (! array_key_exists($path, $this->relationFields)) {
            [$relation, $column] = explode('.', $path, 2);
            $related = str_contains($column, '.') ? null : $this->relatedModel($relation);

            $this->relationFields[$path] = $related === null ? null : $this->relatedField($relation, $related, $column);
        }

        // A Field is mutable: the caller gets its own copy, named by the column.
        return $this->relationFields[$path] === null ? null : clone $this->relationFields[$path];
    }

    /**
     * The resource owning the model a relation points at, or null.
     *
     * @internal
     */
    final public function relationOwner(string $relation): ?Resource
    {
        if (! array_key_exists($relation, $this->relationOwners)) {
            $related = $this->relatedModel($relation);

            $this->relationOwners[$relation] = $related === null ? null : (app(ResourceRegistry::class)->claimsOf($related::class)[0] ?? null);
        }

        return $this->relationOwners[$relation];
    }

    /** @internal */
    final public function useDefinition(ResourceDefinition $definition): static
    {
        $this->definition = $definition;

        return $this;
    }

    /** @internal */
    final public function hasDefinition(): bool
    {
        return $this->definition !== null;
    }

    /** @internal */
    final public function definition(): ResourceDefinition
    {
        return $this->definition ?? throw new LogicException(static::class . ' has no contract: name the YAML of its list or its form ($listYaml, $detailYaml — or the files named after the model) with the app in front (`crm::leads-list`).');
    }

    /**
     * Singular machine name, e.g. `customer`.
     */
    final public function key(): string
    {
        return $this->definition()->key;
    }

    /**
     * Plural machine name, e.g. `customers`.
     */
    final public function plural(): string
    {
        return $this->definition()->plural;
    }

    /**
     * English name of one record, e.g. "customer".
     */
    final public function label(): string
    {
        return $this->definition()->label;
    }

    /**
     * @return class-string<Model>
     */
    final public function modelClass(): string
    {
        return static::model();
    }

    /**
     * What the type is, for machine clients.
     */
    final public function about(): string
    {
        return $this->definition->about ?? '';
    }

    /**
     * Extra wording for one operation's description.
     */
    final public function hint(Operation $operation): string
    {
        return $this->definition?->hints[$operation->value] ?? '';
    }

    /**
     * Whether the signed-in person may run the operation in the tenant of the call.
     */
    final public function permitted(Operation $operation): bool
    {
        $tenantId = TenantHelper::currentTenantId();

        return $tenantId !== null && $this->permittedFor($operation, new ResourceContext($tenantId, user: NoerdAuth::user()));
    }

    /**
     * Whether the user of the context may run the operation; a context without a person may nothing.
     *
     * @internal
     */
    final public function permittedFor(Operation $operation, ResourceContext $context): bool
    {
        return $context->user !== null
            && $this->allowsAccess($context, $operation)
            && $this->objectPermitted($operation, $context);
    }

    /**
     * The headless channels the screens of the resource are open on.
     *
     * @return list<string>
     */
    final public function channels(): array
    {
        return $this->definition->channels ?? [];
    }

    /**
     * Whether calls of the channel reach the resource; the screens always do.
     *
     * @internal
     */
    final public function opensChannel(string $channel): bool
    {
        return $channel === ResourceContext::SCREEN || in_array($channel, $this->channels(), true);
    }

    /**
     * Whether a list of the resource exists on the channel; null without a list YAML.
     *
     * @internal
     */
    final public function opensList(string $channel): ?bool
    {
        $component = $this->listYaml();

        return $component === null ? null : StaticConfigHelper::opensOn('list', $component, $channel);
    }

    /**
     * Whether the form of the resource exists on the channel; null without a detail YAML.
     *
     * @internal
     */
    final public function opensDetail(string $channel): ?bool
    {
        $component = $this->detailYaml();

        return $component === null ? null : StaticConfigHelper::opensOn('detail', $component, $channel);
    }

    /**
     * Whether the type offers the operation to a call; on a headless channel its screens decide.
     *
     * @internal
     */
    final public function offersOn(Operation $operation, ResourceContext $context): bool
    {
        if (! in_array($operation, $this->operations(), true) || ! $this->opensChannel($context->channel)) {
            return false;
        }

        if ($context->channel === ResourceContext::SCREEN) {
            return true;
        }

        $list = $this->opensList($context->channel);
        $detail = $this->opensDetail($context->channel);

        return match ($operation) {
            Operation::List => $list ?? $detail ?? true,
            Operation::Delete => ($detail ?? $list ?? true) || ($list === true && $this->listDeletes($context)),
            default => $detail ?? $list ?? true,
        };
    }

    /**
     * Whether the channel is open and the person may use the screen that offers the call.
     *
     * @internal
     */
    final public function reachableBy(ResourceContext $context, Operation|ResourceAction|null $what = null): bool
    {
        return $this->opensChannel($context->channel) && $this->allowsAccess($context, $what);
    }

    /**
     * Whether the person may use the screen that offers the call; without one any screen counts.
     *
     * @internal
     */
    final public function allowsAccess(ResourceContext $context, Operation|ResourceAction|null $what = null): bool
    {
        $screenAccessService = app(ScreenAccessService::class);

        if ($what === null) {
            return $screenAccessService->allows($this->accessRules(Operation::List), $context->user, $context->tenantId)
                || $screenAccessService->allows($this->accessRules(Operation::Get), $context->user, $context->tenantId);
        }

        return $screenAccessService->allows($this->accessRules($what), $context->user, $context->tenantId);
    }

    /**
     * The one check of a step: its screens, its permission and the named action it requires.
     *
     * @internal
     */
    final public function permitsAction(ResourceAction $action, ResourceContext $context): bool
    {
        if (! $this->reachableBy($context, $action)) {
            return false;
        }

        return $this->reachableBy($context, $action->permission)
            && $this->permittedFor($action->permission, $context)
            && $context->mayPerform($action->requires);
    }

    /**
     * The access rules of a call; a dialog YAML only narrows them.
     *
     * @internal
     *
     * @return list<ScreenAccess|null>
     */
    final public function accessRules(Operation|ResourceAction $what): array
    {
        $screenAccessService = app(ScreenAccessService::class);
        $operation = $what instanceof ResourceAction ? $what->permission : $what;
        $rules = [$screenAccessService->resourceRuleOf($this, $operation === Operation::List)];

        if ($what instanceof ResourceAction && $what->dialog !== null) {
            $rules = [...$rules, ...$screenAccessService->narrowingRulesOf('dialog', $what->dialog)];
        }

        return $rules;
    }

    /**
     * @return list<Operation>
     */
    final public function operations(): array
    {
        return $this->definition->operations ?? Operation::cases();
    }

    /**
     * Field reactions: when the field changes, the closure returns the values with the rule applied.
     *
     * @return array<string, Closure(array<string, mixed>, ?Model): array<string, mixed>>
     */
    public function reactions(): array
    {
        return [];
    }

    /**
     * Start values of a new record that depend on data, which a YAML default cannot state.
     *
     * @param  array<string, mixed>  $given  the values sent; on the screen what the address names
     * @return array<string, mixed>
     */
    public function defaults(array $given = []): array
    {
        return [];
    }

    /**
     * The list YAML as the screen shows it for this request.
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function listLayout(array $config, array $query): array
    {
        return $config;
    }

    /**
     * The detail YAML with the rules that depend on data; it holds on every channel.
     *
     * @param  array<string, mixed>  $layout
     * @param  array<string, mixed>  $query  the address on the screen, elsewhere the scopes of the form
     * @return array<string, mixed>
     */
    public function detailLayout(array $layout, array $query, ?string $modelId): array
    {
        return $layout;
    }

    /**
     * What only the screen draws, on top of detailLayout().
     *
     * @param  array<string, mixed>  $layout
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function screenLayout(array $layout, array $query, ?string $modelId): array
    {
        return $layout;
    }

    /**
     * What the page of the list gets besides the list.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function listProps(array $query): array
    {
        return [];
    }

    /**
     * What the page of the form gets besides the form; `$readOnly` on the record to read.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function detailProps(?Model $record, array $query, bool $readOnly = false): array
    {
        return [];
    }

    /**
     * The fields of create and update; a value without a field is never written.
     *
     * @return list<Field>
     */
    final public function fields(): array
    {
        return $this->definition?->fields() ?? [];
    }

    /**
     * How a related record edited in the form is saved, keyed by relation.
     *
     * @return array<string, RelationFormDefinition>
     */
    public function relationForms(): array
    {
        return [];
    }

    /**
     * The detail YAML: $detailYaml, else the file named after the model.
     */
    final public function detailYaml(): ?string
    {
        return $this->screenYaml($this->detailYaml, 'details', Str::kebab(class_basename(static::model())) . '-detail');
    }

    /**
     * The list YAML: $listYaml, else the file named after the model.
     */
    final public function listYaml(): ?string
    {
        return $this->screenYaml($this->listYaml, 'lists', Str::plural(Str::kebab(class_basename(static::model()))) . '-list');
    }

    /**
     * Relations every read of the type loads along.
     *
     * @return list<string>
     */
    public function eagerLoads(): array
    {
        return [];
    }

    /**
     * Optional filters of the list.
     *
     * @return list<Field>
     */
    final public function listFilters(): array
    {
        return [
            ...array_values(array_map(
                fn(Field $field): Field => (clone $field)->nullable(),
                array_filter($this->fields(), fn(Field $field): bool => $field->isFilterable()),
            )),
            ...($this->definition?->filterFields() ?? []),
        ];
    }

    /**
     * The columns a list searches when its YAML names none: the text columns of its own table.
     *
     * @return list<string>
     */
    final public function defaultSearchColumns(): array
    {
        $columns = [];

        foreach ($this->fields() as $field) {
            if (in_array($field->type(), ['string', 'enum'], true)
                && ! $field->isWriteOnly()
                && ! str_starts_with($field->name, 'custom_attributes.')
                && $this->tableHas($field->name)) {
                $columns[] = $field->name;
            }
        }

        return $columns;
    }

    /**
     * Columns the list may be sorted by.
     *
     * @return list<string>
     */
    final public function sortColumns(): array
    {
        if ($this->definition?->sort !== null) {
            return $this->definition->sort;
        }

        return self::flaggedPaths($this->fields(), fn(Field $field): bool => $field->isSortable() && ! $field->isWriteOnly());
    }

    /**
     * How get, update and delete name the record; empty for a singleton.
     *
     * @return list<Field>
     */
    final public function identifierFields(): array
    {
        if (($identifier = $this->definition?->identifierFields()) !== null) {
            return $identifier;
        }

        $id = $this->hasIntegerKey() ? Field::integer('id') : Field::string('id');

        return [$id->required()->description('The id of the ' . $this->label() . '.')];
    }

    /**
     * Whether a record is named by an incrementing integer, not by a ULID, a UUID or another string.
     */
    final public function hasIntegerKey(): bool
    {
        $model = new ($this->modelClass())();

        return $model->getIncrementing() && in_array($model->getKeyType(), ['int', 'integer'], true);
    }

    final public function belongsToTenant(): bool
    {
        return in_array(BelongsToTenant::class, class_uses_recursive($this->modelClass()), true);
    }

    /**
     * Why the records are not kept apart by tenant, or null.
     */
    final public function missingTenantScope(): ?string
    {
        if ($this->belongsToTenant() || ($this->definition !== null && $this->definition->tenantColumn === null)) {
            return null;
        }

        return sprintf(
            'The model [%s] of the resource [%s] does not name its tenant, so every tenant would read all of its records. Add `use \\%s;` to the model and a filled `tenant_id` column to its table, or declare the records shared with \'tenantColumn\' => null in contract().',
            $this->modelClass(),
            $this->definition->key ?? static::class,
            NoerdModel::class,
        );
    }

    /**
     * The records of the tenant of the call; a model without a tenant scope is refused.
     *
     * @return Builder<Model>
     */
    public function newQuery(): Builder
    {
        $modelClass = $this->modelClass();

        if ($this->belongsToTenant()) {
            return $modelClass::query()->ofTenant(TenantHelper::requireTenantId());
        }

        if (($reason = $this->missingTenantScope()) !== null) {
            throw new LogicException($reason);
        }

        return $modelClass::query();
    }

    /**
     * @param  array<string, mixed>  $identifier
     */
    public function findRecord(array $identifier): ?Model
    {
        $id = $identifier['id'] ?? null;

        if (! is_int($id) && ! is_string($id)) {
            return null;
        }

        return $this->newQuery()->whereKey($this->hasIntegerKey() ? (int) $id : $id)->first();
    }

    /**
     * Narrow the list to the validated filters.
     *
     * @param  Builder<Model>  $query
     * @param  array<string, mixed>  $filters
     */
    public function applyFilters(Builder $query, array $filters): void
    {
        foreach ($this->listFilters() as $filter) {
            if (array_key_exists($filter->name, $filters) && $filters[$filter->name] !== null) {
                $query->where($query->getModel()->qualifyColumn($filter->name), $filters[$filter->name]);
            }
        }
    }

    /**
     * Search word by word: every word must match, in any of the columns.
     *
     * @param  Builder<Model>  $query
     * @param  list<string>  $columns
     * @param  array<string, mixed>  $filters
     */
    public function applySearch(Builder $query, string $search, array $columns, array $filters = []): void
    {
        foreach (preg_split('/\s+/u', mb_trim($search), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $query->where(fn(Builder $wordQuery) => $this->searchWord($wordQuery, $word, $columns, $filters));
        }
    }

    /**
     * Order by the requested column when sortable, else newest first.
     *
     * @param  Builder<Model>  $query
     */
    public function order(Builder $query, ?string $sort = null, string $direction = 'asc'): void
    {
        $model = $query->getModel();

        if ($sort !== null && in_array($sort, $this->sortColumns(), true)) {
            $query->orderBy($model->qualifyColumn($sort), $direction === 'desc' ? 'desc' : 'asc')
                ->orderBy($model->getQualifiedKeyName());

            return;
        }

        $query->latest($model->getQualifiedKeyName());
    }

    /**
     * The read shape of one record, symmetric with the input.
     *
     * @return array<string, mixed>
     */
    public function values(Model $record): array
    {
        $values = ['id' => $record->getKey()];

        if ($record->hasCast('custom_attributes')) {
            $values['custom_attributes'] = is_array($record->custom_attributes) ? $record->custom_attributes : [];
        }

        return array_replace_recursive($values, self::readFields($this->fields(), $record, $this->currentValue(...)));
    }

    /**
     * The title of a record: its title column, else name, title, label or number, else its id.
     */
    final public function title(Model $record): string
    {
        $column = $this->titleColumn();

        if ($column !== null) {
            $title = mb_trim(ListCellFormatter::format($this->currentValue($record, (string) $column['field']), $column));

            if ($title !== '') {
                return $title;
            }
        }

        foreach (['name', 'title', 'label', 'number'] as $attribute) {
            $value = $record->getAttribute($attribute);

            if (is_scalar($value) && (string) $value !== '') {
                return (string) $value;
            }
        }

        return '#' . $record->getKey();
    }

    /**
     * The list column that names a record: `recordTitle: true`, else the first text column.
     *
     * @return array<string, mixed>|null
     */
    final public function titleColumn(): ?array
    {
        $component = $this->listYaml();

        if ($component === null) {
            return null;
        }

        $state = &RequestStateService::bucket('noerd.resource-titles');

        if (! array_key_exists($component, $state)) {
            $columns = (StaticConfigHelper::getListConfig($component, $this->modelClass()) ?: [])['columns'] ?? [];
            $columns = is_array($columns) ? array_values(array_filter($columns, 'is_array')) : [];
            $marked = array_values(array_filter($columns, fn(array $column): bool => ($column['recordTitle'] ?? false) === true && is_string($column['field'] ?? null)));
            $state[$component] = $marked[0] ?? null;

            foreach ($marked === [] ? $columns : [] as $column) {
                if (is_string($column['field'] ?? null) && $column['field'] !== '' && $column['field'] !== 'action'
                    && ($column['show'] ?? true) !== false
                    && ! in_array($column['type'] ?? 'text', self::UNTITLED_COLUMN_TYPES, true)) {
                    $state[$component] = $column;
                    break;
                }
            }
        }

        return $state[$component];
    }

    /**
     * What the record holds for an input field.
     */
    public function currentValue(Model $record, string $field): mixed
    {
        return data_get($record, $field);
    }

    /**
     * How many records a relation tile counts, or null; only a relation or a query-builder method is called.
     */
    final public function relationCount(Model $record, string $relation): ?int
    {
        if ($relation === '' || ! self::countable($record, $relation)) {
            return null;
        }

        $query = $record->{$relation}();

        return $query instanceof Relation || $query instanceof Builder || $query instanceof QueryBuilder
            ? $query->count()
            : null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function performCreate(array $data): Model
    {
        throw new LogicException(static::class . ' cannot create.');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function performUpdate(Model $record, array $data): Model
    {
        throw new LogicException(static::class . ' cannot update.');
    }

    /**
     * Why the record must not be deleted, or null.
     */
    public function deletionBlocker(Model $record): ?string
    {
        return method_exists($record, 'deletionBlocker') ? $record->deletionBlocker() : null;
    }

    public function performDelete(Model $record): void
    {
        throw new LogicException(static::class . ' cannot delete.');
    }

    /**
     * @return list<ResourceAction>
     */
    final public function actions(): array
    {
        $actions = [];

        foreach ($this->definition->actions ?? [] as $name => $action) {
            $actions[] = new ResourceAction(
                name: $name,
                description: $action['description'],
                permission: Operation::from($action['permission']),
                needsRecord: (bool) ($action['record'] ?? false),
                class: $action['class'],
                destructive: (bool) ($action['destructive'] ?? false),
                bulk: (bool) ($action['bulk'] ?? false),
                confirm: isset($action['confirm']) ? (string) $action['confirm'] : null,
                requires: isset($action['requires']) ? (string) $action['requires'] : null,
                dialog: isset($action['dialog']) ? (string) $action['dialog'] : null,
                channels: is_array($action['channels'] ?? null) ? array_values($action['channels']) : null,
            );
        }

        return $actions;
    }

    /**
     * The lookups that name this resource.
     *
     * @return list<ResourceLookup>
     */
    final public function lookups(): array
    {
        $lookups = [];

        foreach (app(ResourceDirectory::class)->lookupsOf(static::class) as $name => $class) {
            $lookup = app($class);
            $lookups[] = new ResourceLookup(
                name: $name,
                description: $lookup->description(),
                parameters: $lookup->inputs(),
                needsRecord: $lookup->needsRecord(),
                class: $class,
            );
        }

        return $lookups;
    }

    /**
     * The object permission of the operation, asked only after the person and the screens of the operation allowed it.
     */
    protected function objectPermitted(Operation $operation, ResourceContext $context): bool
    {
        return $context->user !== null && $operation->permittedAs($this->modelClass(), $context->user, $context->tenantId);
    }

    /**
     * Tell the person once about the record just written.
     *
     * @param  list<array{label: string, value: string, secret?: bool}>  $lines
     */
    final protected function answer(?string $message, Model $record, array $lines = []): void
    {
        app(RecordAnswer::class)->give($record, $message, $lines);
    }

    /**
     * Columns a relation may show of a model no resource owns.
     *
     * @return array<string, list<string>>
     */
    protected function relatedColumns(): array
    {
        return [];
    }

    /**
     * The OR group of one word of the search, for a type whose values are no plain columns.
     *
     * @param  Builder<Model>  $query
     * @param  list<string>  $columns
     * @param  array<string, mixed>  $filters
     */
    protected function searchWord(Builder $query, string $word, array $columns, array $filters): void
    {
        $this->searchColumnsMatch($query, $word, $columns);
    }

    /**
     * @param  Builder<Model>  $query
     * @param  list<string>  $columns
     */
    final protected function searchColumnsMatch(Builder $query, string $search, array $columns): void
    {
        $related = [];

        foreach ($columns as $column) {
            [$relation, $field] = $this->relationColumnOf($column) ?? [null, $column];

            if ($relation === null) {
                // A key of custom_attributes is searched in the JSON column.
                ColumnFilterParser::applyLikeContains($query, str_replace('.', '->', $column), $search, 'or');

                continue;
            }

            $related[$relation][] = $field;
        }

        foreach ($related as $relation => $fields) {
            $query->orWhereHas($relation, function (Builder $relatedQuery) use ($fields, $search): void {
                $relatedQuery->where(function (Builder $any) use ($fields, $search): void {
                    foreach ($fields as $field) {
                        ColumnFilterParser::applyLikeContains($any, $field, $search, 'or');
                    }
                });
            });
        }
    }

    /**
     * Whether relationCount() may call the method: a relation or a public method declared to return a query builder.
     */
    private static function countable(Model $record, string $relation): bool
    {
        if ($record->relationResolver($record::class, $relation) !== null) {
            return true;
        }

        if (! method_exists($record, $relation)) {
            return false;
        }

        $method = new ReflectionMethod($record, $relation);

        if (! $method->isPublic() || $method->isStatic() || $method->getNumberOfRequiredParameters() > 0) {
            return false;
        }

        $type = $method->getReturnType();
        $types = match (true) {
            $type instanceof ReflectionNamedType => [$type],
            $type instanceof ReflectionUnionType => $type->getTypes(),
            default => [],
        };

        if ($types === []) {
            return false;
        }

        foreach ($types as $named) {
            if (! $named instanceof ReflectionNamedType || $named->isBuiltin()) {
                return false;
            }

            $class = $named->getName();

            if (! is_a($class, Relation::class, true) && ! is_a($class, Builder::class, true) && ! is_a($class, QueryBuilder::class, true)) {
                return false;
            }
        }

        return true;
    }

    private static function resourceKey(): string
    {
        return app(ResourceRegistry::class)->keyOf(static::class);
    }

    private static function callContext(): ResourceContext
    {
        return app(ResourceContextService::class)->current(static::class);
    }

    private function screenYaml(string|false|null $declared, string $folder, string $name): ?string
    {
        if ($declared !== null) {
            return $declared === false ? null : $declared;
        }

        if ((new ReflectionClass($this))->isAnonymous()) {
            return null;
        }

        return PackageYaml::component(static::class, $folder, $name);
    }

    /**
     * Whether an open list offers the bulk delete.
     */
    private function listDeletes(ResourceContext $context): bool
    {
        $lists = app(ResourceListResolver::class);

        foreach (array_keys($lists->views($this, $context)) as $view) {
            if (ResourceList::offersBulkDelete($lists->config($this, $context, (string) $view))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The field a related record reads for a column, or null.
     */
    private function relatedField(string $relation, Model $related, string $column): ?Field
    {
        if ($column === $related->getKeyName()) {
            return Field::integer($column);
        }

        $resource = $this->relationOwner($relation);

        if ($resource !== null) {
            foreach ($resource->fields() as $field) {
                if ($field->name === $column && $field->type() !== 'object') {
                    return $field;
                }
            }

            return null;
        }

        if (in_array($column, $related->getHidden(), true) || ! in_array($column, $this->unownedRelatedColumns($relation, $related), true)) {
            return null;
        }

        foreach (SchemaColumnCache::columns($related->getTable(), $related->getConnectionName()) as $spec) {
            if (($spec['name'] ?? null) === $column) {
                return Field::fromArray($column, TableFields::columnSpec($related, $spec));
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function unownedRelatedColumns(string $relation, Model $related): array
    {
        $columns = $this->relatedColumns()[$relation] ?? [];

        foreach (self::UNOWNED_RELATED_COLUMNS as $modelClass => $defaults) {
            if ($related instanceof $modelClass) {
                $columns = [...$columns, ...$defaults];
            }
        }

        return $columns;
    }

    /**
     * The model a to-one relation points at, or null; only a declared relation is ever called.
     */
    private function relatedModel(string $relation): ?Model
    {
        $modelClass = $this->modelClass();
        $model = new $modelClass();

        if ($model->relationResolver($modelClass, $relation) === null) {
            if (! method_exists($model, $relation)) {
                return null;
            }

            $type = (new ReflectionMethod($model, $relation))->getReturnType();

            if (! $type instanceof ReflectionNamedType || ! is_a($type->getName(), Relation::class, true)) {
                return null;
            }
        }

        try {
            $instance = $model->{$relation}();
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        return $instance instanceof BelongsTo || $instance instanceof HasOne || $instance instanceof MorphOne
            ? $instance->getRelated()
            : null;
    }

    private function tableHas(string $column): bool
    {
        $modelClass = $this->modelClass();

        $model = new $modelClass();

        return SchemaColumnCache::hasColumn($model->getTable(), $column, $model->getConnectionName());
    }
}
