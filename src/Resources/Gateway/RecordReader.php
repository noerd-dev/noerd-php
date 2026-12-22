<?php

declare(strict_types=1);

namespace Noerd\Resources\Gateway;

use Generator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Noerd\Helpers\SchemaColumnCache;
use Noerd\Layout\ColumnFilterParser;
use Noerd\Layout\ListFilter;
use Noerd\Resources\Field;
use Noerd\Resources\ListLookup;
use Noerd\Resources\Resource;
use Noerd\Resources\ResourceChannelLimits;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceExport;
use Noerd\Resources\ResourceGateway;
use Noerd\Services\TenantContextService;

/**
 * Reads records for the gateway after it checked tenant and permission.
 *
 * @internal
 */
final class RecordReader
{
    use ValidatesInput;

    private const EXPORT_CHUNK = 200;

    private const LIST_INPUT = ['search', 'view', 'sort', 'direction', 'page', 'per_page', 'filters', 'column_filters'];

    /**
     * @param  array<string, mixed>  $input
     * @return LengthAwarePaginator<int, Model>
     */
    public function page(ResourceCall $call, array $input): LengthAwarePaginator
    {
        $validated = $this->validateListInput($call, $input);

        return $this->orderedQuery($call, $validated)->paginate(
            (int) ($validated['per_page'] ?? ResourceGateway::DEFAULT_PER_PAGE),
            ['*'],
            'page',
            (int) ($validated['page'] ?? 1),
        );
    }

    /**
     * One page of the records in the read shape.
     *
     * @param  array<string, mixed>  $input
     * @param  list<string>|null  $columns
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function shaped(ResourceCall $call, array $input, ?array $columns = null): LengthAwarePaginator
    {
        $columns = $this->answeredColumns($call, $input, $columns);
        $page = $this->page($call, $input);
        $paths = $call->relationPaths($columns ?? $call->listColumnPaths());
        $records = $page->getCollection();

        $this->loadRelations($call->resource, $records, $paths);

        $page->setCollection($records->map(function (Model $record) use ($call, $columns, $paths): array {
            $values = $this->values($call, $record, $paths);

            return $columns === null ? $values : $this->onlyColumns($values, $columns);
        }));

        return $page;
    }

    /**
     * Every record the input selects, without a page, read lazily.
     *
     * @param  array<string, mixed>  $input
     * @param  list<array{field: string, label?: string, type?: string}>  $columns
     */
    public function export(ResourceCall $call, array $input, array $columns): ResourceExport
    {
        $query = $this->orderedQuery($call, $this->validateListInput($call, Arr::except($input, ['page', 'per_page'])));
        $query->orderBy($query->getModel()->getQualifiedKeyName());

        $declared = $call->declaredPaths();
        $columns = array_values(array_filter(
            $columns,
            fn(array $column): bool => is_string($column['field'] ?? null) && ResourceGateway::declares($declared, $column['field'], $call->resource),
        ));
        $paths = $call->relationPaths(array_column($columns, 'field'));

        return new ResourceExport($columns, function () use ($call, $query, $paths): Generator {
            $page = 1;

            do {
                $rows = TenantContextService::run($call->tenantId(), function () use ($call, $query, $paths, $page): array {
                    $records = (clone $query)->forPage($page, self::EXPORT_CHUNK)->get();
                    $this->loadRelations($call->resource, $records, $paths);

                    return $records->map(fn(Model $record): array => $this->values($call, $record, $paths))->all();
                });

                yield from $rows;
                $page++;
            } while (count($rows) === self::EXPORT_CHUNK);
        });
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<Model>
     */
    public function query(ResourceCall $call, mixed $search, array $filters, ?string $view = null): Builder
    {
        $resource = $call->resource;
        $query = $resource->newQuery();
        $search = is_scalar($search) ? mb_trim((string) $search) : null;

        if ($resource->eagerLoads() !== []) {
            $query->with($resource->eagerLoads());
        }

        foreach ($call->extensions() as $extension) {
            if ($query->getQuery()->columns === null) {
                $query->select($query->getModel()->qualifyColumn('*'));
            }

            $extension->query($query);
        }

        $resource->applyFilters($query, $this->withoutRanges($call, $query, $filters, $view));

        // A list tied to a parent shows nothing without it, unless the scope is optional.
        foreach ($call->list($view)->requiredScopes as $scope) {
            if (($filters[$scope] ?? null) === null || $filters[$scope] === '' || $filters[$scope] === []) {
                $query->whereRaw('1 = 0');
            }
        }

        if ($search !== null && $search !== '') {
            $resource->applySearch($query, $search, $call->list($view)->searchColumns, $filters);
        }

        return $query;
    }

    /**
     * The value of a lookup. Nothing is written and no transaction is opened.
     *
     * @param  int|string|array<string, mixed>|null  $identifier
     * @param  array<string, mixed>  $parameters
     */
    public function lookup(ResourceCall $call, string $name, int|string|array|null $identifier, array $parameters): mixed
    {
        $lookup = $call->lookup($name);

        if (! $call->permits($lookup->permission())) {
            throw new AuthorizationException(__('This action is unauthorized.'));
        }

        $record = $lookup->needsRecord ? $this->find($call, $identifier ?? []) : null;
        self::refuseUndeclared($call->context, $parameters, $lookup->parameters);

        $rules = [];
        foreach ($lookup->parameters as $field) {
            $rules += $field->validationRules(true);
        }

        $validated = $this->validate($this->clean($parameters), $rules);
        $instance = app($lookup->class)->actingAs($call->context->user);
        $services = [];

        if ($instance instanceof ListLookup) {
            $services[Builder::class] = $this->filtered($call, array_filter(['filters' => $validated['filters'] ?? null, 'search' => $validated['search'] ?? null], fn(mixed $value): bool => $value !== null));
        }

        return $instance->handler()->call($instance, $record, $validated, $services);
    }

    /**
     * @param  int|string|array<string, mixed>  $identifier
     */
    public function find(ResourceCall $call, int|string|array $identifier): Model
    {
        $resource = $call->resource;
        $identifier = is_array($identifier) ? $identifier : ['id' => $identifier];

        $rules = [];
        foreach ($resource->identifierFields() as $field) {
            $rules += $field->validationRules(true);
        }

        $validator = Validator::make($identifier, $rules);
        $record = $validator->fails() ? null : $resource->findRecord($validator->validated());

        if (! $record instanceof Model) {
            throw (new ModelNotFoundException())->setModel($resource->modelClass(), array_values(array_filter($identifier, 'is_scalar')));
        }

        return $this->withExtensionColumns($call, $record);
    }

    /**
     * Records the caller selected in the read shape of the form, their relations loaded once.
     *
     * @param  Collection<int, Model>  $records
     * @return list<array<string, mixed>>
     */
    public function shapeAll(ResourceCall $call, Collection $records): array
    {
        $layout = $call->layout();
        $this->loadRelations($call->resource, $records, $call->relationPaths([...$layout->shown, ...$layout->conditions]));

        return $records->map(fn(Model $record): array => $this->shape($call, $record))->values()->all();
    }

    /**
     * Records the caller selected in the read shape of the list, for a person who reads no single record.
     *
     * @param  Collection<int, Model>  $records
     * @return list<array<string, mixed>>
     */
    public function rowsOf(ResourceCall $call, Collection $records): array
    {
        $columns = $call->list()->columns;
        $paths = $call->relationPaths($columns ?? $call->listColumnPaths());
        $this->loadRelations($call->resource, $records, $paths);

        return $records->map(function (Model $record) use ($call, $columns, $paths): array {
            $values = $this->values($call, $record, $paths);

            return $columns === null ? $values : [...$this->onlyColumns($values, $columns), ...(array_key_exists(ResourceGateway::VERSION, $values) ? [ResourceGateway::VERSION => $values[ResourceGateway::VERSION]] : [])];
        })->values()->all();
    }

    /**
     * One record in the read shape, narrowed to what the form of the call shows.
     *
     * @return array<string, mixed>
     */
    public function shape(ResourceCall $call, Model $record): array
    {
        $layout = $call->layout(record: $record);
        $values = $this->values($call, $record, $call->relationPaths([...$layout->shown, ...$layout->conditions]));
        $shape = ['id' => $values['id'] ?? $record->getKey()];

        foreach ([...$layout->shown, ...$layout->conditions, ...$layout->scopes] as $path) {
            if (Arr::has($values, $path)) {
                data_set($shape, $path, data_get($values, $path));
            }
        }

        if (array_key_exists(ResourceGateway::VERSION, $values)) {
            $shape[ResourceGateway::VERSION] = $values[ResourceGateway::VERSION];
        }

        return $shape;
    }

    /**
     * @param  list<string>  $paths
     * @return array<string, mixed>
     */
    public function values(ResourceCall $call, Model $record, array $paths = []): array
    {
        $resource = $call->resource;
        $values = $resource->values($record);

        foreach ($paths as $path) {
            if (! Arr::has($values, $path)) {
                data_set($values, $path, $this->relatedValue($call, $record, $path));
            }
        }

        foreach ($call->extensions() as $extension) {
            $values = array_replace_recursive($values, $extension->values($record));
        }

        if (($version = $this->version($call, $record)) !== null) {
            $values[ResourceGateway::VERSION] = $version;
        }

        return $values;
    }

    /**
     * A fingerprint of the stored row; hidden columns stay out of it, for they change without an edit.
     */
    public function version(ResourceCall $call, Model $record): ?string
    {
        $stored = $record->getRawOriginal();

        if (! $record->usesTimestamps() || $record->getUpdatedAtColumn() === null || ! isset($stored[$record->getUpdatedAtColumn()])) {
            return null;
        }

        $row = array_diff_key(array_intersect_key($stored, $call->tableColumns()), array_flip($record->getHidden()));
        ksort($row);
        $row = array_map(fn(mixed $value): mixed => is_scalar($value) ? (string) $value : $value, $row);

        return mb_substr(hash_hmac('sha256', serialize($row), (string) config('app.key')), 0, 32);
    }

    /**
     * The records a list input selects, without order or page.
     *
     * @param  array<string, mixed>  $input
     * @return Builder<Model>
     */
    public function filtered(ResourceCall $call, array $input): Builder
    {
        $validated = $this->validateListInput($call, $input);
        $query = $this->query($call, $validated['search'] ?? null, (array) ($validated['filters'] ?? []), $validated['view'] ?? null);
        $this->applyColumnFilters($call, $query, (array) ($validated['column_filters'] ?? []), $validated['view'] ?? null);

        return $query;
    }

    /**
     * A related column, read through its owning resource; null when the user may not read it.
     */
    private function relatedValue(ResourceCall $call, Model $record, string $path): mixed
    {
        if (! $call->mayReadRelation($path)) {
            return null;
        }

        [$relation, $column] = explode('.', $path, 2);
        $related = data_get($record, $relation);

        if (! $related instanceof Model) {
            return null;
        }

        $owner = $call->resource->relationOwner($relation);

        return $call->resource->relationField($path)?->readValue($owner === null ? $related->getAttribute($column) : $owner->currentValue($related, $column));
    }

    /**
     * Read a record again through the query of its extensions, when they change it.
     */
    private function withExtensionColumns(ResourceCall $call, Model $record): Model
    {
        if ($call->extensions() === []) {
            return $record;
        }

        $query = $call->resource->newQuery()->select($record->qualifyColumn('*'));
        $plain = $query->toSql();

        foreach ($call->extensions() as $extension) {
            $extension->query($query);
        }

        return $query->toSql() === $plain ? $record : ($query->whereKey($record->getKey())->first() ?? $record);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function validateListInput(ResourceCall $call, array $input): array
    {
        $view = is_string($input['view'] ?? null) && $input['view'] !== '' ? $input['view'] : null;
        $offered = $call->listFilters($view);

        $rules = [
            'search' => ['nullable', 'string', 'max:255'],
            'view' => ['nullable', 'string', 'max:255'],
            'sort' => ['nullable', 'string', Rule::in($call->sortColumns($view))],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:' . ResourceChannelLimits::maxPerPage($call->context)],
            'filters' => ['nullable', 'array'],
            'column_filters' => ['nullable', 'array'],
            'column_filters.*' => ['nullable', 'string', 'max:255'],
        ];

        foreach ($offered as $filter) {
            $rules += $filter->validationRules(false, 'filters.');
        }

        $input = $this->withPlainFilters($this->clean($input), $offered);

        if ($call->context->isMachine()) {
            $this->refuseUnknownFilters($call, $input, $offered, $view);
        }

        // A relative period such as `this_month` is a day before it is checked.
        foreach (array_intersect($call->list($view)->ranges, ListFilter::DATE_KINDS) as $field => $kind) {
            if (in_array($input['filters'][$field] ?? null, ListFilter::DATE_PRESETS, true)) {
                $input['filters'][$field] = ListFilter::resolveDate($input['filters'][$field], $kind);
            }
        }

        $validated = $this->validate($input, $rules);

        // Only the filters the list offers narrow the records.
        if (is_array($validated['filters'] ?? null)) {
            $validated['filters'] = Arr::only($validated['filters'], array_map(fn(object $filter): string => $filter->name, $offered));
        }

        return $validated;
    }

    /**
     * A filter reads its value as text or as `1` and `0`, whatever type it travelled as.
     *
     * @param  array<string, mixed>  $input
     * @param  list<Field>  $offered
     * @return array<string, mixed>
     */
    private function withPlainFilters(array $input, array $offered): array
    {
        foreach (is_array($input['column_filters'] ?? null) ? $input['column_filters'] : [] as $field => $value) {
            $input['column_filters'][$field] = match (true) {
                is_bool($value) => $value ? '1' : '0',
                is_int($value), is_float($value) => (string) $value,
                default => $value,
            };
        }

        foreach ($offered as $filter) {
            $value = $input['filters'][$filter->name] ?? null;

            if ($filter->type() === 'boolean' && is_string($value) && in_array(mb_strtolower($value), ['true', 'false'], true)) {
                $input['filters'][$filter->name] = mb_strtolower($value) === 'true';
            }
        }

        return $input;
    }

    /**
     * A filter that does not apply would answer every record as if it did.
     *
     * @param  array<string, mixed>  $input
     * @param  list<Field>  $offered
     *
     * @throws ValidationException
     */
    private function refuseUnknownFilters(ResourceCall $call, array $input, array $offered, ?string $view): void
    {
        $columns = $call->columnFilters($view);
        $filters = is_array($input['filters'] ?? null) ? $input['filters'] : [];
        $columnFilters = is_array($input['column_filters'] ?? null) ? $input['column_filters'] : [];
        $errors = [];

        // The REST API hands `columns` over beside the input.
        $parameters = $call->context->channel === ResourceContext::API ? [...self::LIST_INPUT, 'columns'] : self::LIST_INPUT;

        foreach ([
            '' => [$input, $parameters],
            'filters.' => [$filters, array_map(fn(Field $filter): string => $filter->name, $offered)],
            'column_filters.' => [$columnFilters, array_keys($columns)],
        ] as $prefix => [$sent, $allowed]) {
            foreach (array_diff(array_map(strval(...), array_keys($sent)), $allowed) as $name) {
                $errors[$prefix . $name] = self::unknownName($prefix . $name, $allowed);
            }
        }

        foreach (array_intersect_key($columnFilters, $columns) as $name => $expression) {
            if (is_string($expression) && ColumnFilterParser::unreadable($columns[$name], $expression)) {
                $errors['column_filters.' . $name] = __('This value cannot be read by the filter: :value', ['value' => $expression]);
            }
        }

        self::refuse($errors);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return Builder<Model>
     */
    private function orderedQuery(ResourceCall $call, array $validated): Builder
    {
        if (($validated['view'] ?? null) !== null) {
            $call->list($validated['view']);
        }

        $query = $this->query($call, $validated['search'] ?? null, (array) ($validated['filters'] ?? []), $validated['view'] ?? null);
        $this->applyColumnFilters($call, $query, (array) ($validated['column_filters'] ?? []), $validated['view'] ?? null);
        $sort = $validated['sort'] ?? null;
        $direction = ($validated['direction'] ?? 'asc') === 'desc' ? 'desc' : 'asc';

        $list = $call->list($validated['view'] ?? null);

        if ($sort === null && $list->defaultSort !== null && in_array($list->defaultSort, $call->sortColumns($validated['view'] ?? null), true)) {
            [$sort, $direction] = [$list->defaultSort, $list->defaultDirection];
        }

        $group = $list->group;

        if ($group !== null && $group->field !== $sort && in_array($group->field, $call->resource->sortColumns(), true)) {
            $query->orderBy($query->getModel()->qualifyColumn($group->field), $group->direction);
        }

        foreach ($sort === null ? [] : $call->extensions() as $extension) {
            if ($extension->order($query, $sort, $direction)) {
                return $query;
            }
        }

        $call->resource->order($query, $sort, $direction);

        return $query;
    }

    /**
     * @param  Builder<Model>  $query
     * @param  array<string, mixed>  $filters
     */
    private function applyColumnFilters(ResourceCall $call, Builder $query, array $filters, ?string $view = null): void
    {
        if ($filters === []) {
            return;
        }

        $types = $call->columnFilters($view);

        foreach (array_intersect_key($filters, $types) as $field => $raw) {
            if (! is_string($raw) || mb_trim($raw) === '') {
                continue;
            }

            $type = $types[$field];
            [$relation, $column] = $call->resource->relationColumnOf((string) $field) ?? [null, (string) $field];

            if ($relation !== null) {
                ColumnFilterParser::applyRelation($query, $relation, $column, $type, $raw);

                continue;
            }

            ColumnFilterParser::apply($query, str_replace('.', '->', (string) $field), $type, $raw);
        }
    }

    /**
     * The fields every row answers; null for the whole read shape.
     *
     * @param  array<string, mixed>  $input
     * @param  list<string>|null  $requested
     * @return list<string>|null
     *
     * @throws ValidationException
     */
    private function answeredColumns(ResourceCall $call, array $input, ?array $requested): ?array
    {
        $listed = $call->list(is_string($input['view'] ?? null) ? $input['view'] : null)->columns;

        if ($requested === null) {
            return $listed;
        }

        $offered = $listed ?? $call->declaredPaths();
        $answered = array_values(array_filter(
            $requested,
            fn(string $column): bool => $listed === null ? ResourceGateway::declares($offered, $column) : in_array($column, $listed, true),
        ));

        // Every row carries its id.
        $unknown = array_diff($requested, $answered, ['id']);

        if ($call->context->isMachine() && $unknown !== []) {
            self::refuse(['columns' => self::unknownName(implode(', ', $unknown), ['id', ...$offered])]);
        }

        return $answered;
    }

    /**
     * A date or year filter on a column of the table narrows to its period; the resource only sees the others.
     *
     * @param  Builder<Model>  $query
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function withoutRanges(ResourceCall $call, Builder $query, array $filters, ?string $view): array
    {
        $table = $query->getModel()->getTable();

        foreach ($call->list($view)->ranges as $field => $kind) {
            if (! array_key_exists($field, $filters) || ! SchemaColumnCache::hasColumn($table, $field, $query->getModel()->getConnectionName())) {
                continue;
            }

            $value = $filters[$field];
            unset($filters[$field]);

            if (is_scalar($value) && mb_trim((string) $value) !== '') {
                ListFilter::constrain($query, $query->qualifyColumn($field), $kind, (string) $value);
            }
        }

        return $filters;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  list<string>  $columns
     * @return array<string, mixed>
     */
    private function onlyColumns(array $values, array $columns): array
    {
        $row = ['id' => $values['id'] ?? null];

        foreach ($columns as $column) {
            if (Arr::has($values, $column)) {
                data_set($row, $column, data_get($values, $column));
            }
        }

        return $row;
    }

    /**
     * @param  iterable<Model>  $records
     * @param  list<string>  $paths
     */
    private function loadRelations(Resource $resource, iterable $records, array $paths): void
    {
        $relations = array_values(array_unique(array_map(fn(string $path): string => (string) $resource->relationColumnOf($path)[0], $paths)));

        if ($relations !== []) {
            (new EloquentCollection(is_array($records) ? $records : iterator_to_array($records, false)))->loadMissing($relations);
        }
    }
}
