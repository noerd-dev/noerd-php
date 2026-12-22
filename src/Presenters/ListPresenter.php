<?php

declare(strict_types=1);

namespace Noerd\Presenters;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator as Page;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Noerd\Data\ListGroup;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\FormatHelper;
use Noerd\Helpers\KeyboardShortcutHelper;
use Noerd\Helpers\LayoutFields;
use Noerd\Helpers\ListCellRenderer;
use Noerd\Helpers\ListColumnIntrospection;
use Noerd\Helpers\ListPermissions;
use Noerd\Helpers\ModalPosition;
use Noerd\Helpers\SchemaColumnCache;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Helpers\StepName;
use Noerd\Http\Frame;
use Noerd\Http\ResourceRoutes;
use Noerd\Layout\ColumnFilterParser;
use Noerd\Layout\FieldNames;
use Noerd\Layout\ListCellFormatter;
use Noerd\Layout\ListFilter;
use Noerd\Layout\OptionSource;
use Noerd\Resources\ListLookup;
use Noerd\Resources\Resource;
use Noerd\Resources\ResourceChannelLimits;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceExport;
use Noerd\Resources\ResourceGateway;
use Noerd\Resources\ResourceLayoutResolver;
use Noerd\Resources\ResourceList;
use Noerd\Resources\ResourceListResolver;
use Noerd\Resources\ResourceRegistry;
use Noerd\Services\RelationFieldRegistryService;
use Noerd\Services\RelationTitleResolverService;
use Noerd\Shell\HeaderToolContext;
use Noerd\Shell\ShellRegistry;
use Throwable;

/**
 * The list of a resource as the client draws it; its state is the query string.
 *
 * @internal
 */
final class ListPresenter
{
    public const DEFAULT_PER_PAGE = 50;

    public const MAX_PER_PAGE = 200;

    private const PER_PAGE_OPTIONS = [10, 25, 50, 100, 200];

    private const ACTION_COLUMN = 'action';

    public function __construct(
        private readonly ResourceGateway $gateway,
        private readonly ResourceRegistry $registry,
        private readonly ResourceListResolver $lists,
        private readonly RelationTitleResolverService $relationTitleResolverService,
        private readonly RelationFieldRegistryService $relationFieldRegistryService,
    ) {}

    /**
     * The seconds of `poll:`, at least 5; null while the YAML names none.
     */
    public static function pollSeconds(mixed $poll): ?int
    {
        return is_int($poll) && $poll > 0 ? max(5, $poll) : null;
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array{scope?: array<string, mixed>, values?: array<string, mixed>, embedded?: bool, route?: string|null}  $options
     * @return array<string, mixed>
     */
    public function present(string $type, array $query, array $options = []): array
    {
        [
            'resource' => $resource, 'context' => $context, 'config' => $config, 'columns' => $columns, 'views' => $views, 'view' => $view,
            'select' => $select, 'selectMany' => $selectMany, 'embedded' => $embedded, 'sortable' => $sortable, 'sortField' => $sortField, 'sortAsc' => $sortAsc,
            'filterTypes' => $filterTypes, 'columnFilters' => $columnFilters, 'perPage' => $perPage, 'headerFilters' => $headerFilters, 'input' => $input,
        ] = $this->state($type, $query, $options);

        $denied = false;

        try {
            $page = $this->gateway->rows($type, $context, $input);
        } catch (AuthorizationException) {
            $denied = true;
            $page = new LengthAwarePaginator([], 0, $perPage, 1);
        }

        $rows = collect($page->items())->values();

        $this->relationTitleResolverService->primeColumns($columns, $rows);

        $values = $options['values'] ?? [];
        $scope = is_array($options['scope'] ?? null) ? $options['scope'] : [];
        $route = is_string($options['route'] ?? null) && $options['route'] !== '' ? $options['route'] : null;
        $openRecord = $config['openRecord'] ?? null;
        $rowLink = match (true) {
            $openRecord === false => null,
            is_array($openRecord) && (isset($openRecord['route']) || isset($openRecord['url'])) => $this->targetLink($openRecord),
            default => $this->recordLink($config, $route, $scope),
        };
        // A picker hands a record back: its header offers no way to make or run something else.
        $actions = $denied || $select ? [] : array_values(array_filter($config['actions'] ?? [], 'is_array'));
        $asPage = $this->opensRecordsAsPage($config, $embedded);
        $kinds = $this->actionKinds($resource, $context);
        $headerActions = $this->headerActions($actions, $values, $asPage, $route, $scope, $denied ? [] : array_filter($kinds, fn(array $kind): bool => ! $kind['record']), $denied ? [] : DetailPresenter::offeredLookups($resource, $context, ofRecord: false));
        $bulkActions = $denied || $select ? [] : $this->bulkActions($config, $route, $scope, $values, $kinds);
        $rowActions = $denied || $select ? [] : $this->rowActionDefinitions($resource, $context, $columns);
        $component = $resource->listYaml();
        $tools = $select ? [] : app(ShellRegistry::class)->headerTools(new HeaderToolContext(
            HeaderToolContext::LIST,
            $resource->key(),
            $component === null ? null : ($view === ResourceListResolver::DEFAULT_VIEW ? $component : "{$component}--{$view}"),
            $resource->modelClass(),
            query: [...Arr::except($query, ['page', 'per_page']), ...$scope],
            url: $denied || $embedded || $route === null ? null : LinkResolver::url("{$route}.index", $scope),
        ));
        $update = $denied || $select ? null : $this->updateTarget($resource, $route);
        $edits = $update === null ? [] : $this->editors($columns, $update);
        $group = $denied ? null : ListGroup::of($config);
        $totalWeight = array_sum(array_map(self::weight(...), $columns)) ?: 1;
        $searchable = ! ($config['disableSearch'] ?? false);

        return [
            'listId' => $type . ($embedded ? '-embedded' : '') . ($select ? '-select' : ''),
            'modalPosition' => ModalPosition::of($config),
            'objectAccessDenied' => $denied,
            'select' => $select,
            'title' => __((string) ($config['title'] ?? '')),
            'description' => ! empty($config['description']) ? __((string) $config['description']) : null,
            'sortField' => $sortField ?? 'id',
            'sortAsc' => $sortAsc,
            'search' => (string) ($input['search'] ?? ''),
            'columns' => array_map(fn(array $column): array => [
                'field' => (string) ($column['field'] ?? ''),
                'label' => __((string) ($column['label'] ?? '')),
                'type' => (string) ($column['type'] ?? 'text'),
                'align' => (string) ($column['align'] ?? 'left'),
                'widthPercent' => round((self::weight($column) / $totalWeight) * 100, 2),
                'sortable' => in_array($column['field'] ?? null, $sortable, true),
                'translatable' => (bool) ($column['translatable'] ?? false),
                'filter' => array_key_exists((string) ($column['field'] ?? ''), $filterTypes)
                    ? $this->columnFilter((string) ($column['type'] ?? 'text'), $column['options'] ?? [], (string) ($columnFilters[$column['field']] ?? ''))
                    : null,
                'edit' => $edits[$column['field'] ?? ''] ?? null,
            ], $columns),
            'rows' => $this->rows($columns, $rows, $select, $rowLink, $rowActions, $route, $scope, $asPage, $edits, $group, $select ? $resource->titleColumn() : null, $select ? $this->pickedFields($resource, $config) : []),
            'groups' => $group === null ? [] : $this->groups($type, $context, $group, Arr::except($input, ['page', 'per_page', 'sort', 'direction']), $columns, is_array($config['columns'] ?? null) ? $config['columns'] : [], $rows),
            'reorderUrl' => $update === null || $group !== null ? null : $this->reorderUrl($config, $update, $input, $sortField, $sortAsc, $route, $scope),
            'multiSelect' => $bulkActions !== [] || ($selectMany && ! $denied),
            'returnsSelection' => $selectMany && ! $denied,
            'showLineNumbers' => (bool) ($config['showLineNumbers'] ?? false),
            'displayMode' => ($config['displayMode'] ?? null) === 'grid' ? 'grid' : 'table',
            'gridColumns' => max(1, min(6, (int) ($config['gridColumns'] ?? 4))),
            'poll' => self::pollSeconds($config['poll'] ?? null),
            'bulkActions' => $bulkActions,
            'pagination' => $this->pagination($page),
            'summary' => $denied ? null : $this->summaryRow($type, $context, $config, Arr::except($input, ['page', 'per_page', 'sort', 'direction']), $columns),
            'header' => [...$this->header($config, $page, $views, $view, $headerActions, $columns, $columnFilters, $searchable, $denied ? [] : $headerFilters), 'tools' => $tools],
        ];
    }

    /**
     * Every record the query selects, without paging, with the columns the list shows.
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $options
     */
    public function records(string $type, array $query, array $options = []): ResourceExport
    {
        ['context' => $context, 'columns' => $columns, 'input' => $input] = $this->state($type, $query, $options);

        $columns = array_values(array_filter($columns, fn(array $column): bool => ($column['field'] ?? null) !== self::ACTION_COLUMN));

        return $this->gateway->export(
            $type,
            $context,
            Arr::except($input, ['page', 'per_page']),
            array_map(fn(array $column): array => ['label' => __((string) ($column['label'] ?? $column['field']))] + $column, $columns),
        );
    }

    /**
     * The address `openRecord:` names for a row, or null while the list opens the record itself.
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $row
     */
    public function recordTarget(array $config, array $row): ?string
    {
        $target = is_array($config['openRecord'] ?? null) ? $this->targetLink($config['openRecord']) : null;

        return $target === null ? null : ($target($row)['url'] ?? null);
    }

    /**
     * Whether one of the list views declares the bulk action and the person's permissions allow it.
     *
     * @param  array<string, mixed>  $query
     */
    public function offersBulkAction(string $type, string $action, array $query = []): bool
    {
        $resource = $this->registry->get($type);
        $web = ResourceContext::screen();

        foreach (array_keys($this->lists->views($resource, $web)) ?: [ResourceListResolver::DEFAULT_VIEW] as $view) {
            $config = $this->config($resource, $web, (string) $view, $query);

            if ($action === ResourceList::DELETE_SELECTED) {
                if (ResourceList::offersBulkDelete($config)) {
                    return true;
                }

                continue;
            }

            foreach ($config['bulkActions'] ?? [] as $declared) {
                if (StepName::of($declared) === $action) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The share of a column in the list width; the row menu takes 0 (as narrow as its content).
     *
     * @param  array<string, mixed>  $column
     */
    private static function weight(array $column): float
    {
        return (float) ($column['width'] ?? (($column['field'] ?? null) === self::ACTION_COLUMN ? 0 : 1));
    }

    /**
     * @param  Builder<Model>  $rows
     * @param  array<int, mixed>  $fields
     * @return array<string, float>
     */
    private static function sums(Builder $rows, array $fields): array
    {
        $table = $rows->getModel()->getTable();
        $sums = [];

        foreach ($fields as $field) {
            if (! is_string($field) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $field) !== 1) {
                continue;
            }

            $sums[$field] = round((float) (SchemaColumnCache::hasColumn($table, $field)
                ? (clone $rows)->sum($rows->getModel()->qualifyColumn($field))
                : DB::query()->fromSub((clone $rows)->toBase(), 'summed')->sum($field)), 2);
        }

        return $sums;
    }

    /**
     * @param  Builder<Model>  $rows
     * @return array<string, array{count: int, sums: array<string, float>}>
     */
    private static function groupFigures(Builder $rows, ListGroup $group): array
    {
        $query = DB::query()->fromSub((clone $rows)->toBase(), 'grouped');
        $grammar = $query->getGrammar();
        $query->select($group->field)->selectRaw('count(*) as noerd_count')->groupBy($group->field);

        foreach ($group->sum as $index => $field) {
            $query->selectRaw("sum({$grammar->wrap($field)}) as noerd_sum_{$index}");
        }

        $figures = [];

        foreach ($query->get() as $row) {
            $sums = [];

            foreach ($group->sum as $index => $field) {
                $sums[$field] = round((float) $row->{"noerd_sum_{$index}"}, 2);
            }

            $figures[ListGroup::key($row->{$group->field})] = ['count' => (int) $row->noerd_count, 'sums' => $sums];
        }

        return $figures;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private static function openRecordOption(array $config, string $key): ?string
    {
        $value = is_array($config['openRecord'] ?? null) ? ($config['openRecord'][$key] ?? null) : null;

        return is_string($value) ? $value : null;
    }

    /**
     * The title a row of a picker hands back, as the list shows it (a language map in the reader's language).
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>|null  $titleColumn
     */
    private static function pickedTitle(array $row, ?array $titleColumn): ?string
    {
        foreach ([...($titleColumn !== null && is_string($titleColumn['field'] ?? null) ? [$titleColumn] : []), ['field' => 'name'], ['field' => 'title']] as $column) {
            $value = data_get($row, $column['field']);

            if (is_array($value) && ! array_is_list($value)) {
                $column['translatable'] = true;
            }

            $title = mb_trim(ListCellFormatter::format($value, $column));

            if ($title !== '') {
                return $title;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    private static function pickedValues(array $row, array $fields): array
    {
        $values = [];

        foreach ($fields as $field) {
            if (Arr::has($row, $field)) {
                data_set($values, $field, data_get($row, $field));
            }
        }

        return $values;
    }

    /**
     * The page size of a screen list never exceeds what the screen channel answers.
     */
    private static function maxPerPage(): int
    {
        return min(self::MAX_PER_PAGE, ResourceChannelLimits::maxPerPageOf(ResourceContext::SCREEN));
    }

    /**
     * @return list<int>
     */
    private static function perPageOptions(): array
    {
        $max = self::maxPerPage();
        $options = array_values(array_filter(self::PER_PAGE_OPTIONS, fn(int $option): bool => $option <= $max));

        return in_array($max, $options, true) ? $options : [...$options, $max];
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function state(string $type, array $query, array $options): array
    {
        $resource = $this->registry->get($type);
        $web = ResourceContext::screen();
        $selectMany = ($query['select'] ?? null) === 'many';
        $select = $selectMany || filter_var($query['select'] ?? false, FILTER_VALIDATE_BOOL);
        $embedded = (bool) ($options['embedded'] ?? false);

        $offered = $this->lists->views($resource, $web);
        $views = $select ? [] : $offered;
        $view = is_string($query['view'] ?? null) && array_key_exists($query['view'], $views) ? $query['view'] : ResourceListResolver::defaultView($offered);
        $config = $this->config($resource, $web, $view, $query);
        $config['columns'] = array_map(
            fn(mixed $column): mixed => is_array($column) && isset($column['options']) ? [...$column, 'options' => OptionSource::resolve($column)] : $column,
            is_array($config['columns'] ?? null) ? $config['columns'] : [],
        );
        $scope = array_filter($options['scope'] ?? [], fn(mixed $value): bool => $value !== null && $value !== '' && $value !== []);
        $config['scopes'] = [...(array) ($config['scopes'] ?? []), ...array_values(array_diff(array_keys($scope), ResourceLayoutResolver::scopes($config)))];
        $context = ResourceContext::screenList($config);

        $columns = array_values(array_filter(
            $config['columns'],
            fn(mixed $column): bool => is_array($column) && ($column['show'] ?? true) !== false,
        ));
        $sortable = $this->gateway->sortColumns($type, $context);
        [$sortField, $sortAsc] = $this->sort($query, $config, $sortable);
        $filterTypes = $embedded ? [] : $this->gateway->columnFilterTypes($type, $context);
        $columnFilters = $this->columnFilters($query, $columns, $filterTypes);
        $perPage = $this->perPage($query);
        $headerFilters = $this->headerFilters($resource, $config, $query, $scope);

        $input = array_filter([
            'search' => is_string($query['search'] ?? null) && mb_trim($query['search']) !== '' ? $query['search'] : null,
            'sort' => $sortField,
            'direction' => $sortAsc ? 'asc' : 'desc',
            'page' => max(1, (int) ($query['page'] ?? 1)),
            'per_page' => $perPage,
            // The scope of an embedded list is fixed: a dropdown never widens it.
            'filters' => [...array_column(array_filter($headerFilters, fn(array $filter): bool => $filter['applies']), 'applied', 'field'), ...$scope],
            'column_filters' => $columnFilters,
        ], fn(mixed $value): bool => $value !== null && $value !== []);

        return compact('resource', 'context', 'config', 'columns', 'views', 'view', 'select', 'selectMany', 'embedded', 'sortable', 'sortField', 'sortAsc', 'filterTypes', 'columnFilters', 'perPage', 'headerFilters', 'input');
    }

    /**
     * The dropdown filters above the list with the choice of the query string.
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $scope
     * @return list<array{field: string, label: string, kind: string, value: string, valueLabel: string, isCustomDate: bool, options: list<array{value: string, label: string}>, applies: bool, applied: string}>
     */
    private function headerFilters(Resource $resource, array $config, array $query, array $scope): array
    {
        $definitions = [];

        foreach (is_array($config['filters'] ?? null) ? $config['filters'] : [] as $filter) {
            if (is_array($filter)) {
                $definitions[] = ListFilter::fromArray($filter, $resource->modelClass(), translate: true);
            }
        }

        $filterable = array_map(fn(object $field): string => $field->name, $resource->listFilters());
        $chosen = is_array($query['filter'] ?? null) ? $query['filter'] : [];
        $presented = [];

        foreach ($definitions as $definition) {
            if (array_key_exists($definition->field, $scope)) {
                continue;
            }

            $definition = $definition->forModel($resource->modelClass())->within($scope);
            $options = $definition->resolvedOptions();
            $isDate = in_array($definition->kind, ListFilter::DATE_KINDS, true);

            if (! $isDate && $options === []) {
                continue;
            }

            // An empty filter in the query string is still a choice: only a missing one takes its default.
            $value = array_key_exists($definition->field, $chosen) ? ($chosen[$definition->field] ?? '') : ($definition->defaultValue() ?? '');
            $value = is_scalar($value) ? (string) $value : '';

            $applied = $isDate ? (string) (ListFilter::resolveDate($value, $definition->kind) ?? '') : $value;
            if (! $isDate && $value !== '' && ! array_key_exists($value, $options)) {
                $value = $applied = '';
            }

            $presented[] = [
                'field' => $definition->field,
                'label' => $definition->label,
                'kind' => $isDate ? 'date' : 'picklist',
                'value' => $applied === '' ? '' : $value,
                'valueLabel' => $applied === '' ? '' : (string) ($options[$value] ?? ($isDate ? FormatHelper::date($applied) : $value)),
                'isCustomDate' => $isDate && $applied !== '' && ! array_key_exists($value, $options),
                'options' => array_map(fn(int|string $key, string $label): array => ['value' => (string) $key, 'label' => $label], array_keys($options), array_values($options)),
                'applies' => $applied !== '' && in_array($definition->field, $filterable, true),
                'applied' => $applied,
            ];
        }

        return $presented;
    }

    /**
     * The bulk actions the person may use: the built-in delete first, then the YAML `bulkActions:`.
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $scope
     * @param  array<string, mixed>  $values
     * @param  array<string, array{dialog: bool, confirm: string|null, destructive: bool, record: bool}>  $kinds
     * @return list<array{name: string, label: string, icon: string|null, variant: string, confirm: string|null, destructive: bool, url: string, modal: bool}>
     */
    private function bulkActions(array $config, ?string $route, array $scope, array $values = [], array $kinds = []): array
    {
        $presented = [];

        if (ResourceList::offersBulkDelete($config) && $route !== null) {
            $presented[] = [
                'name' => ResourceList::DELETE_SELECTED,
                'label' => __('Delete'),
                'icon' => 'trash',
                'variant' => 'danger',
                'confirm' => __('Delete the selected entries?'),
                'destructive' => true,
                'url' => LinkResolver::url("{$route}.bulk", ['action' => ResourceList::DELETE_SELECTED, ...$scope]),
                'modal' => false,
            ];
        }

        foreach (is_array($config['bulkActions'] ?? null) ? $config['bulkActions'] : [] as $action) {
            if (! is_array($action)) {
                continue;
            }

            $page = is_string($action['route'] ?? null);
            $name = $page ? $action['route'] : StepName::of($action);
            $kind = ! $page && is_string($name) ? ($kinds[$name] ?? null) : null;
            $dialog = $kind !== null && $kind['dialog'];
            $url = match (true) {
                $page => LinkResolver::fromYaml($action, $values)['url'] ?? null,
                $dialog && $route !== null => LinkResolver::url("{$route}.type-dialog", ['dialog' => $name, ...$scope]),
                is_string($name) && $route !== null => LinkResolver::url("{$route}.bulk", ['action' => $name, ...$scope]),
                default => null,
            };

            if ($url === null) {
                continue;
            }

            $presented[] = [
                'name' => (string) $name,
                'label' => __((string) ($action['label'] ?? '')),
                'icon' => is_string($action['icon'] ?? null) ? $action['icon'] : null,
                'variant' => in_array($action['style'] ?? null, ['danger', 'primary'], true) ? $action['style'] : 'secondary',
                'confirm' => $this->confirmOf($action, $kind),
                'destructive' => $kind['destructive'] ?? false,
                'url' => $url,
                'modal' => $page || $dialog,
            ];
        }

        return $presented;
    }

    /**
     * @return array{url: string, modal: true, newTab: false}|null
     */
    private function dialogLink(?string $url): ?array
    {
        return $url === null ? null : ['url' => $url, 'modal' => true, 'newTab' => false];
    }

    /**
     * The steps the person may run, by name.
     *
     * @return array<string, array{dialog: bool, confirm: string|null, destructive: bool, record: bool}>
     */
    private function actionKinds(Resource $resource, ResourceContext $context): array
    {
        $kinds = [];

        foreach ($this->gateway->actions($resource->key(), $context) as $action) {
            if ($resource->permitsAction($action, $context)) {
                $kinds[$action->name] = ['dialog' => $action->opensDialog(), 'confirm' => $action->confirm, 'destructive' => $action->destructive, 'record' => $action->needsRecord];
            }
        }

        return $kinds;
    }

    /**
     * The question an entry asks first; a dialog asks when it is sent.
     *
     * @param  array<string, mixed>  $entry
     * @param  array{dialog: bool, confirm: string|null, destructive: bool, record: bool}|null  $kind
     */
    private function confirmOf(array $entry, ?array $kind): ?string
    {
        $confirm = $kind === null ? ($entry['confirm'] ?? null) : ($kind['dialog'] ? null : $kind['confirm']);

        return empty($confirm) ? null : __((string) $confirm);
    }

    /**
     * @param  list<array<string, mixed>>  $columns
     * @return list<array<string, mixed>>
     */
    private function rowActionDefinitions(Resource $resource, ResourceContext $context, array $columns): array
    {
        $declared = [];

        foreach ($columns as $column) {
            if (($column['field'] ?? null) === self::ACTION_COLUMN && is_array($column['actions'] ?? null)) {
                $declared = array_values(array_filter($column['actions'], 'is_array'));
            }
        }

        if ($declared === []) {
            return [];
        }

        $kinds = $this->actionKinds($resource, $context);
        $lookups = DetailPresenter::offeredLookups($resource, $context);

        return array_values(array_map(
            fn(array $action): array => [...$action, 'kind' => StepName::of($action) !== null ? $kinds[StepName::of($action)] : null],
            array_filter(
                $declared,
                fn(array $action): bool => isset($action['lookup']) ? in_array($action['lookup'], $lookups, true) : StepName::of($action) === null || isset($kinds[StepName::of($action)]),
            ),
        ));
    }

    /**
     * @param  list<array<string, mixed>>  $definitions
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $scope
     * @return list<array{label: string, icon: string|null, confirm: string|null, link: array<string, mixed>|null, url: string|null}>
     */
    private function rowActions(array $definitions, array $row, string $id, ?string $route, array $scope): array
    {
        $presented = [];

        foreach ($definitions as $action) {
            $link = null;
            $url = null;

            $step = StepName::of($action);

            if (isset($action['lookup'])) {
                $link = $id === '' ? null : LinkResolver::ofLookup($action, [$action['lookup']], $route, $id, $row, $scope);
            } elseif ($step !== null && ($action['kind']['dialog'] ?? false)) {
                $dialog = $id !== '' && $route !== null
                    ? LinkResolver::url("{$route}.dialog", ['modelId' => $id, 'dialog' => $step, ...$scope])
                    : null;
                $link = $dialog === null ? null : ['url' => $dialog, 'modal' => true, 'newTab' => false];
            } elseif ($step !== null) {
                $url = $id !== '' && $route !== null
                    ? LinkResolver::url("{$route}.action", ['modelId' => $id, 'action' => $step, ...$scope])
                    : null;
            } else {
                $link = LinkResolver::fromYaml($action, [...$row, 'modelId' => $id]);
            }

            if ($link === null && $url === null) {
                continue;
            }

            $presented[] = [
                'label' => __((string) ($action['label'] ?? '')),
                'icon' => is_string($action['icon'] ?? null) ? $action['icon'] : null,
                'confirm' => $this->confirmOf($action, $action['kind'] ?? null),
                'destructive' => $action['kind']['destructive'] ?? false,
                'link' => $link,
                'url' => $url,
            ];
        }

        return $presented;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function config(Resource $resource, ResourceContext $context, string $view, array $query = []): array
    {
        $config = $resource->listLayout($this->lists->config($resource, $context, $view) ?? [], $query);

        // The YAML selects among the declared fields, it never unlocks one.
        if (is_array($config['columns'] ?? null)) {
            $declared = $this->gateway->declaredPaths($resource->key(), ResourceContext::screenList([]));
            $config['columns'] = array_values(array_filter(
                $config['columns'],
                fn(mixed $column): bool => is_array($column)
                    && is_string($column['field'] ?? null)
                    && ($column['field'] === self::ACTION_COLUMN || ResourceGateway::declares($declared, $column['field'], $resource)),
            ));
        }

        $config = ListColumnIntrospection::applyAutoTypes($config, ListColumnIntrospection::instance($resource->modelClass()));

        return ListPermissions::strip($config, $resource->modelClass(), array_keys($this->actionKinds($resource, $context)));
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $config
     * @param  list<string>  $sortable
     * @return array{0: string|null, 1: bool}
     */
    private function sort(array $query, array $config, array $sortable): array
    {
        if (is_string($query['sort'] ?? null) && in_array($query['sort'], $sortable, true)) {
            return [$query['sort'], ($query['direction'] ?? 'asc') !== 'desc'];
        }

        [$field, $direction] = ResourceList::sortingOf($config, $sortable);

        return [$field, $direction === 'asc'];
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function perPage(array $query): int
    {
        $perPage = (int) ($query['per_page'] ?? self::DEFAULT_PER_PAGE);

        return min($perPage < 1 ? self::DEFAULT_PER_PAGE : $perPage, self::maxPerPage());
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  list<array<string, mixed>>  $columns
     * @param  array<string, string>  $filterTypes
     * @return array<string, string>
     */
    private function columnFilters(array $query, array $columns, array $filterTypes): array
    {
        $shown = array_column($columns, 'field');
        $filters = [];

        foreach (is_array($query['cf'] ?? null) ? $query['cf'] : [] as $field => $expression) {
            if (is_string($expression) && mb_trim($expression) !== '' && in_array($field, $shown, true) && array_key_exists((string) $field, $filterTypes)) {
                $filters[(string) $field] = $expression;
            }
        }

        return $filters;
    }

    /**
     * @return array{kind: string, value: string, active: bool, emptiness: bool|null, error: string|null, options: list<array{value: string, label: string}>, placeholder: string}
     */
    private function columnFilter(string $type, mixed $options, string $value): array
    {
        $isBool = in_array($type, ['bool', 'boolCheck'], true);
        $options = is_array($options) ? $options : [];

        return [
            'kind' => $isBool ? 'bool' : ($options !== [] ? 'options' : 'text'),
            'value' => $value,
            'active' => $value !== '',
            'emptiness' => ColumnFilterParser::emptiness($value),
            'error' => ColumnFilterParser::unreadable($type, $value) ? __('This value cannot be read, the filter does not apply.') : null,
            'options' => array_map(fn(mixed $option, int|string $key): array => [
                'value' => (string) (is_array($option) ? ($option['value'] ?? '') : $key),
                'label' => __((string) (is_array($option) ? ($option['label'] ?? $option['value'] ?? '') : $option)),
            ], $options, array_keys($options)),
            'placeholder' => match (true) {
                in_array($type, ['number', 'currency'], true) => __('e.g. >0 or <=10'),
                in_array($type, ['date', 'datetime'], true) => __('e.g. >=2026-01-01'),
                default => __('e.g. =value or text'),
            },
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $columns
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  (Closure(array<string, mixed>): (array{url: string, modal: bool}|null))|null  $rowLink
     * @param  list<array<string, mixed>>  $rowActions
     * @param  array<string, mixed>  $scope
     * @param  array<string, array{kind: string, options: list<array{value: string, label: string}>, required: bool, step: string|null}>  $edits
     * @param  array<string, mixed>|null  $titleColumn
     * @param  list<string>  $pickedFields
     * @return list<array<string, mixed>>
     */
    private function rows(array $columns, Collection $rows, bool $select, ?Closure $rowLink, array $rowActions = [], ?string $route = null, array $scope = [], bool $asPage = false, array $edits = [], ?ListGroup $group = null, ?array $titleColumn = null, array $pickedFields = []): array
    {
        $presented = [];

        foreach ($rows as $position => $row) {
            $id = ListCellFormatter::text(data_get($row, 'id'));
            $menu = $rowActions === [] ? [] : $this->rowActions($rowActions, $row, $id, $route, $scope);

            $presented[] = [
                'key' => $id !== '' ? $id : (string) $position,
                'position' => $position,
                'id' => $id,
                'link' => $select || $rowLink === null ? null : $this->openedAs($rowLink($row), $asPage),
                'values' => $select ? self::pickedValues($row, $pickedFields) : null,
                'title' => $select ? self::pickedTitle($row, $titleColumn) : null,
                'group' => $group === null ? null : ListGroup::key(data_get($row, $group->field)),
                'updateUrl' => $edits === [] || $id === '' ? null : LinkResolver::url("{$route}.update", ['modelId' => $id, ...$scope]),
                'version' => $edits === [] ? null : data_get($row, ResourceGateway::VERSION),
                'cells' => array_map(
                    fn(array $column): array => ($column['field'] ?? null) === self::ACTION_COLUMN
                        ? ['kind' => 'rowActions', 'actions' => $menu]
                        : [...$this->cell($column, $row, $asPage), ...(isset($edits[$column['field'] ?? '']) ? ['value' => data_get($row, $column['field'])] : [])],
                    $columns,
                ),
            ];
        }

        return $presented;
    }

    /**
     * What a picker hands back of a record: the columns of the list, its title and what a relation field shows.
     *
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    private function pickedFields(Resource $resource, array $config): array
    {
        $title = $resource->titleColumn()['field'] ?? null;

        return array_values(array_unique([
            'id',
            ...array_filter(array_column(is_array($config['columns'] ?? null) ? $config['columns'] : [], 'field'), 'is_string'),
            ...(is_string($title) ? [$title] : []),
            ...$this->relationFieldRegistryService->pickedFields($resource->modelClass()),
        ]));
    }

    /**
     * The form fields the person may change from the list, by name; null without the permission or the form.
     *
     * @return array<string, array<string, mixed>>|null
     */
    private function updateTarget(Resource $resource, ?string $route): ?array
    {
        $component = $resource->detailYaml();

        if ($component === null || $route === null || ! Route::has("{$route}.update") || ! ResourceRoutes::opens("{$route}.edit") || ! AccessHelper::canWriteObject($resource->modelClass())) {
            return null;
        }

        $layout = StaticConfigHelper::getComponentFields($component, $resource->modelClass());
        $fields = is_array($layout['fields'] ?? null) ? $layout['fields'] : [];
        $writable = ($layout['readOnly'] ?? false) === true ? [] : app(DetailPresenter::class)->writableFields($fields);
        $byName = [];

        LayoutFields::walk($fields, function (array $field) use (&$byName, $writable): void {
            $name = FieldNames::of($field);

            if ($name !== null && in_array($name, $writable, true)) {
                $byName[$name] = $field;
            }
        });

        return $byName;
    }

    /**
     * How an `editable: true` column is edited in its cell, read off the form field of the same name.
     *
     * @param  list<array<string, mixed>>  $columns
     * @param  array<string, array<string, mixed>>  $fields
     * @return array<string, array{kind: string, options: list<array{value: string, label: string}>, required: bool, step: string|null}>
     */
    private function editors(array $columns, array $fields): array
    {
        $editors = [];

        foreach ($columns as $column) {
            $name = (string) ($column['field'] ?? '');
            $field = ($column['editable'] ?? false) === true ? ($fields[$name] ?? null) : null;
            $kind = $field === null ? null : match ((string) ($field['type'] ?? 'text')) {
                '', 'text', 'email', 'phone', 'tel', 'url' => 'text',
                'number', 'currency' => 'number',
                'date' => 'date',
                'checkbox' => 'checkbox',
                'select', 'picklist', 'setupCollectionSelect' => 'select',
                default => null,
            };

            if ($kind === null) {
                continue;
            }

            $rows = $kind === 'select' ? OptionSource::resolve($field) : [];

            $editors[$name] = [
                'kind' => $kind,
                'options' => array_values(array_map(fn(mixed $option): array => [
                    'value' => (string) (is_array($option) ? ($option['value'] ?? '') : $option),
                    'label' => __((string) (is_array($option) ? ($option['label'] ?? $option['value'] ?? '') : $option)),
                ], $rows)),
                'required' => ($field['required'] ?? false) === true,
                'step' => $kind === 'number' ? (string) ($field['step'] ?? (($field['type'] ?? '') === 'currency' ? '0.01' : 'any')) : null,
            ];
        }

        return $editors;
    }

    /**
     * Where the rows are sorted by hand: only while the whole order is in view.
     *
     * @param  array<string, array<string, mixed>>  $fields
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $scope
     */
    private function reorderUrl(array $config, array $fields, array $input, ?string $sortField, bool $sortAsc, ?string $route, array $scope): ?string
    {
        $field = $config['reorder'] ?? null;
        $narrowed = isset($input['search']) || isset($input['column_filters']) || array_diff_key($input['filters'] ?? [], $scope) !== [];

        return ! is_string($field) || ! isset($fields[$field]) || $narrowed || $sortField !== $field || ! $sortAsc
            ? null
            : LinkResolver::url("{$route}.reorder", $scope);
    }

    /**
     * The headings of the groups on the page with the figures of the whole group.
     *
     * @param  array<string, mixed>  $input
     * @param  list<array<string, mixed>>  $columns
     * @param  array<int, mixed>  $declared
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return list<array{key: string, label: string, count: int|null, summary: list<array{text: string|null, alignRight: bool}>|null}>
     */
    private function groups(string $type, ResourceContext $context, ListGroup $group, array $input, array $columns, array $declared, Collection $rows): array
    {
        $figures = [];

        try {
            $figures = $this->gateway->listSummary($type, $context, $input, fn(Builder $query): array => self::groupFigures($query, $group));
        } catch (Throwable $exception) {
            report($exception);
        }

        $column = collect($declared)->first(fn(mixed $column): bool => is_array($column) && ($column['field'] ?? null) === ($group->heading ?? $group->field)) ?? [];
        $groups = [];

        foreach ($rows as $row) {
            $key = ListGroup::key(data_get($row, $group->field));

            if (isset($groups[$key])) {
                continue;
            }

            $label = data_get($row, $group->heading ?? $group->field);
            $text = is_bool($label)
                ? __($label ? 'Yes' : 'No')
                : ($label === null || $label === '' ? '' : (string) ListCellFormatter::format($label, ['type' => 'text', ...$column, 'field' => $group->field]));

            $groups[$key] = [
                'key' => $key,
                'label' => $text === '' ? __('Without assignment') : $text,
                'count' => $figures[$key]['count'] ?? null,
                'summary' => $group->sum === [] || ! isset($figures[$key]) ? null : $this->summary($columns, $figures[$key]['sums']),
            ];
        }

        return array_values($groups);
    }

    /**
     * The row of the YAML `summary:` (sums or a {@see ListLookup}), null when there is none or it fails.
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $input
     * @param  list<array<string, mixed>>  $columns
     * @return list<array{text: string|null, alignRight: bool}>|null
     */
    private function summaryRow(string $type, ResourceContext $context, array $config, array $input, array $columns): ?array
    {
        $yaml = is_array($config['summary'] ?? null) ? $config['summary'] : null;

        if ($yaml === null) {
            return null;
        }

        try {
            $values = is_string($yaml['lookup'] ?? null)
                ? $this->gateway->lookup($type, $yaml['lookup'], $context, null, array_filter(['filters' => $input['filters'] ?? null, 'search' => $input['search'] ?? null], fn(mixed $value): bool => $value !== null && $value !== ''))
                : $this->gateway->listSummary($type, $context, $input, fn(Builder $rows): array => self::sums($rows, is_array($yaml['sum'] ?? null) ? $yaml['sum'] : []));
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        if (! is_array($values)) {
            return null;
        }

        if (is_string($yaml['label'] ?? null)) {
            foreach ($columns as $column) {
                $field = (string) ($column['field'] ?? '');

                if ($field !== '' && $field !== 'action' && ! array_key_exists($field, $values)) {
                    $values[$field] = __($yaml['label']);
                    break;
                }
            }
        }

        return $this->summary($columns, $values);
    }

    /**
     * @param  list<array<string, mixed>>  $columns
     * @param  array<string, mixed>  $values
     * @return list<array{text: string|null, alignRight: bool}>
     */
    private function summary(array $columns, array $values): array
    {
        return array_map(function (array $column) use ($values): array {
            $field = (string) ($column['field'] ?? '');
            $type = (string) ($column['type'] ?? 'text');
            $text = null;

            if ($field !== '' && array_key_exists($field, $values) && $values[$field] !== null) {
                $text = in_array($type, ['number', 'currency', 'date', 'datetime'], true)
                    ? (string) ListCellFormatter::format($values[$field], [...$column, 'field' => $field, 'type' => $type])
                    : ListCellFormatter::text($values[$field]);
            }

            return [
                'text' => $text,
                'alignRight' => ($column['align'] ?? null) === 'right' || in_array($type, ['number', 'currency'], true),
            ];
        }, $columns);
    }

    /**
     * @param  array<string, mixed>  $column
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function cell(array $column, array $row, bool $asPage = false): array
    {
        $field = (string) ($column['field'] ?? '');
        $type = (string) ($column['type'] ?? 'text');
        $value = data_get($row, $field) ?? '';
        $format = array_merge($column, ['field' => $field, 'type' => $type]);
        $cell = $this->cellOfType($type, $value, $format, $column, $row, $asPage);
        $view = ListCellRenderer::registeredView($column);

        if (is_string($column['empty'] ?? null) && array_key_exists('text', $cell) && in_array($value, ['', 0, '0', false], true)) {
            $cell['text'] = __($column['empty']);
        }

        if ($view !== null) {
            $cell['renderer'] = ['key' => $view, ...ListCellRenderer::data($value, $row, $format)];
        }

        return $cell;
    }

    /**
     * @param  array<string, mixed>  $format
     * @param  array<string, mixed>  $column
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function cellOfType(string $type, mixed $value, array $format, array $column, array $row, bool $asPage): array
    {
        return match ($type) {
            'relationLink' => ['kind' => $type, 'text' => ListCellFormatter::text($value), 'link' => $this->cellLink($column, $row, $asPage)],
            'bool', 'boolCheck' => ['kind' => $type, 'truthy' => ListCellFormatter::truthy($value)],
            'date', 'datetime' => ['kind' => $type, 'text' => $value ? ListCellFormatter::format($value, $format) : ''],
            'badge' => [
                'kind' => $type,
                'text' => ListCellFormatter::format($value, $format),
                'color' => ListCellFormatter::badgeColor($value, is_array($column['options'] ?? null) ? $column['options'] : []),
            ],
            'number', 'currency', 'relationBadge', 'customAttribute' => ['kind' => $type, 'text' => ListCellFormatter::format($value, $format)],
            'badgeWithText' => ['kind' => $type, 'badgeWithText' => ListCellFormatter::badgeWithText($value)],
            'coloredText' => ['kind' => $type, 'coloredText' => ListCellFormatter::coloredText($value)],
            'preview' => ['kind' => $type, 'preview' => ListCellFormatter::preview($value)],
            default => [
                'kind' => 'text',
                'text' => ListCellFormatter::format($value, $format),
            ],
        };
    }

    /**
     * Where a `relationLink` cell leads; a row without a related record gets no link, never a create form.
     *
     * @param  array<string, mixed>  $column
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    private function cellLink(array $column, array $row, bool $asPage): ?array
    {
        $arguments = is_array($column['arguments'] ?? null) ? $column['arguments'] : [];

        foreach (LinkResolver::arguments($arguments, $row) as $name => $value) {
            if (is_string($arguments[$name]) && str_starts_with($arguments[$name], '$') && ($value === null || $value === '')) {
                return null;
            }
        }

        $link = LinkResolver::fromYaml([...$column, 'arguments' => $arguments], $row);

        return isset($column['in']) ? $link : $this->openedAs($link, $asPage);
    }

    /**
     * The YAML `actions:` as header buttons; the first one takes the new-entry shortcut.
     *
     * @param  list<array<string, mixed>>  $actions
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $scope
     * @param  array<string, array{dialog: bool, confirm: string|null, destructive: bool, record: bool}>  $recordless
     * @param  list<string>  $lookups
     * @return list<array<string, mixed>>
     */
    private function headerActions(array $actions, array $values, bool $asPage = false, ?string $route = null, array $scope = [], array $recordless = [], array $lookups = []): array
    {
        $presented = [];

        foreach ($actions as $index => $action) {
            $name = StepName::of($action);
            $kind = is_string($name) && ! isset($action['route']) ? ($recordless[$name] ?? false) : null;
            $arguments = LinkResolver::arguments(is_array($action['arguments'] ?? null) ? $action['arguments'] : [], $values);
            $url = is_array($kind) && ! $kind['dialog'] && $route !== null ? LinkResolver::url("{$route}.bulk", [...$arguments, 'action' => $name, ...$scope]) : null;
            $link = match (true) {
                isset($action['lookup']) => LinkResolver::ofLookup($action, $lookups, $route, null, $values, $scope),
                $kind === null => LinkResolver::fromYaml($action, $values),
                is_array($kind) && $kind['dialog'] && $route !== null => $this->dialogLink(LinkResolver::url("{$route}.type-dialog", [...$arguments, 'dialog' => $name, ...$scope])),
                default => null,
            };

            if (isset($action['route']) && ! isset($action['in'])) {
                $link = $this->openedAs($link, $asPage);
            }

            if ($link === null && $url === null) {
                continue;
            }

            $shortcut = $action['shortcut'] ?? ($index === 0 ? config('noerd.keyboard_shortcuts.new_entry', 'n') : null);

            $presented[] = [
                'index' => $index,
                'label' => __((string) ($action['label'] ?? '')),
                'icon' => $action['icon'] ?? null,
                'link' => $link,
                'url' => $url,
                'confirm' => is_array($kind) ? $this->confirmOf($action, $kind) : null,
                'destructive' => is_array($kind) && $kind['destructive'],
                'secondary' => ($action['style'] ?? null) === 'secondary',
                'shortcut' => is_string($shortcut) && $shortcut !== ''
                    ? $this->shortcut('action_' . ($action['route'] ?? $index), $shortcut)
                    : null,
            ];
        }

        return $presented;
    }

    /**
     * Only a list that is the browser page opens records as a page: in a modal or a form it would lose its surroundings.
     *
     * @param  array<string, mixed>  $config
     */
    private function opensRecordsAsPage(array $config, bool $embedded): bool
    {
        if ($embedded || Frame::active()) {
            return false;
        }

        return (self::openRecordOption($config, 'in') ?? config('noerd.lists.open_record.in', 'modal')) === 'page';
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $scope
     * @return (Closure(array<string, mixed>): (array{url: string, modal: bool}|null))|null
     */
    private function recordLink(array $config, ?string $route, array $scope): ?Closure
    {
        if ($route === null) {
            return null;
        }

        $wanted = self::openRecordOption($config, 'as') ?? config('noerd.lists.open_record.as', 'edit');
        $name = null;

        foreach (array_unique([$wanted === 'show' ? 'show' : 'edit', 'edit', 'show']) as $page) {
            if (Route::has("{$route}.{$page}") && ResourceRoutes::opens("{$route}.{$page}")) {
                $name = "{$route}.{$page}";

                break;
            }
        }

        if ($name === null) {
            return null;
        }

        return function (array $row) use ($name, $scope): ?array {
            $url = isset($row['id']) ? LinkResolver::url($name, ['modelId' => $row['id'], ...$scope]) : null;

            return $url === null ? null : ['url' => $url, 'modal' => true];
        };
    }

    /**
     * @param  array<string, mixed>  $link
     * @return (Closure(array<string, mixed>): (array{url: string, modal: bool}|null))|null
     */
    private function targetLink(array $link): ?Closure
    {
        if (is_string($link['url'] ?? null)) {
            return function (array $row) use ($link): ?array {
                $resolved = LinkResolver::fromYaml([...$link, 'in' => $link['in'] ?? 'modal'], $row);

                return $resolved === null ? null : ['url' => $resolved['url'], 'modal' => $resolved['modal']];
            };
        }

        if (! is_string($link['route'] ?? null)) {
            return null;
        }

        $link = Arr::only($link, ['route', 'in', 'arguments']);

        return function (array $row) use ($link): ?array {
            $arguments = is_array($link['arguments'] ?? null) ? $link['arguments'] : [];

            foreach (LinkResolver::arguments($arguments, $row) as $name => $value) {
                if (is_string($arguments[$name]) && str_starts_with($arguments[$name], '$') && ($value === null || $value === '')) {
                    return null;
                }
            }

            $resolved = LinkResolver::fromYaml([...$link, 'arguments' => $arguments], $row);

            return $resolved === null ? null : ['url' => $resolved['url'], 'modal' => $resolved['modal']];
        };
    }

    /**
     * @param  array<string, mixed>|null  $link
     * @return array<string, mixed>|null
     */
    private function openedAs(?array $link, bool $asPage): ?array
    {
        return $link === null || ! $asPage ? $link : [...$link, 'modal' => false];
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  Page<int, mixed>  $page
     * @param  array<string, string>  $views
     * @param  list<array<string, mixed>>  $actions
     * @param  list<array<string, mixed>>  $columns
     * @param  array<string, string>  $columnFilters
     * @param  list<array<string, mixed>>  $headerFilters
     * @return array<string, mixed>
     */
    private function header(array $config, Page $page, array $views, string $view, array $actions, array $columns, array $columnFilters, bool $searchable, array $headerFilters = []): array
    {
        $labels = array_column($columns, 'label', 'field');
        $chips = [];

        foreach ($columnFilters as $field => $expression) {
            $chips[] = ['field' => $field, 'label' => __((string) ($labels[$field] ?? $field)), 'value' => $expression];
        }

        $primary = array_values(array_filter($actions, fn(array $action): bool => ! $action['secondary']));
        $secondary = array_values(array_filter($actions, fn(array $action): bool => $action['secondary']));

        return [
            'totalFormatted' => FormatHelper::number((float) $page->total(), 0),
            'views' => count($views) > 1 ? array_map(fn(string $key, string $title): array => [
                'key' => $key,
                'title' => __($title),
                'active' => $key === $view,
            ], array_keys($views), array_values($views)) : [],
            'search' => $searchable ? $this->shortcut('search_focus', 's') : null,
            'secondary' => $secondary,
            'primary' => $primary,
            'filters' => array_map(fn(array $filter): array => Arr::except($filter, ['applies', 'applied']), $headerFilters),
            'chips' => $chips,
            'hasClearAll' => count($chips) + count(array_filter($headerFilters, fn(array $filter): bool => $filter['value'] !== '')) > 1,
            'hasFilters' => $chips !== [] || $headerFilters !== [],
            'hasFilterRow' => $searchable || $chips !== [] || $headerFilters !== [],
        ];
    }

    /**
     * @param  Page<int, mixed>  $page
     * @return array<string, mixed>
     */
    private function pagination(Page $page): array
    {
        return [
            'currentPage' => $page->currentPage(),
            'perPage' => $page->perPage(),
            'total' => $page->total(),
            'from' => $page->firstItem(),
            'to' => $page->lastItem(),
            'onFirstPage' => $page->currentPage() <= 1,
            'hasMorePages' => $page->hasMorePages(),
            'summary' => __(':from-:to of :total', [
                'from' => FormatHelper::number((float) ($page->firstItem() ?? 0), 0),
                'to' => FormatHelper::number((float) ($page->lastItem() ?? 0), 0),
                'total' => FormatHelper::number((float) $page->total(), 0),
            ]),
            'perPageOptions' => self::perPageOptions(),
        ];
    }

    /**
     * @return array{shortcut: string, badge: string}
     */
    private function shortcut(string $configKey, string $default): array
    {
        $shortcut = config("noerd.keyboard_shortcuts.{$configKey}", $default);

        return [
            'shortcut' => is_string($shortcut) && $shortcut !== '' ? $shortcut : $default,
            'badge' => KeyboardShortcutHelper::parse($configKey, $default)['badge'],
        ];
    }
}
