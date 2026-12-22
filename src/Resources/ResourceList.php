<?php

declare(strict_types=1);

namespace Noerd\Resources;

use Noerd\Data\ListGroup;
use Noerd\Helpers\StepName;
use Noerd\Layout\ListFilter;

/**
 * The list a call uses: what it searches, answers, filters, sorts and runs. No channel may do more.
 */
final readonly class ResourceList
{
    public const BULK_DELETE = 'enableBulkDelete';

    public const DELETE_SELECTED = 'delete_selected';

    /**
     * @param  list<string>  $searchColumns  the paths the search looks in
     * @param  list<string>|null  $columns  the paths a row answers (`id` always comes along); null: the whole read shape
     * @param  string  $view  `default` or the key of the list view
     * @param  list<string>  $shown  the paths of the columns the list shows
     * @param  list<string>  $filters  the fields its dropdown filters (`filters:`) narrow by
     * @param  list<string>  $scopes  the parent fields it is tied to (`scopes:`)
     * @param  list<string>  $actions  the actions of the resource its row menu and its bulk actions name
     * @param  string|null  $defaultSort  the field it is sorted by while a call names none
     * @param  list<string>  $requiredScopes  the scopes without which it lists nothing
     * @param  list<string>  $lookups  the lookups of the resource it names
     * @param  string|null  $reorder  the number its rows are sorted by hand with
     * @param  array<string, string>  $ranges  the kind of each date or year filter, by field
     */
    public function __construct(
        public array $searchColumns = [],
        public ?array $columns = null,
        public string $view = 'default',
        public array $shown = [],
        public array $filters = [],
        public array $scopes = [],
        public array $actions = [],
        public ?string $defaultSort = null,
        public array $requiredScopes = [],
        public array $lookups = [],
        public ?ListGroup $group = null,
        public ?string $reorder = null,
        public string $defaultDirection = 'desc',
        public array $ranges = [],
    ) {}

    /**
     * The sorting of a list while a call names none: its `defaultSort`, else the number its rows are moved by.
     *
     * @param  array<string, mixed>  $config
     * @param  list<string>|null  $sortable  null: whatever the YAML names
     * @return array{0: string|null, 1: 'asc'|'desc'}
     */
    public static function sortingOf(array $config, ?array $sortable = null): array
    {
        $default = $config['defaultSort'] ?? null;
        $sorting = match (true) {
            is_array($default) => [$default['field'] ?? null, ($default['direction'] ?? 'desc') === 'asc' ? 'asc' : 'desc'],
            default => [$config['reorder'] ?? null, 'asc'],
        };

        return is_string($sorting[0]) && ($sortable === null || in_array($sorting[0], $sortable, true)) ? $sorting : [null, 'desc'];
    }

    /**
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    public static function actionsOf(array $config): array
    {
        $names = [];

        foreach (is_array($config['columns'] ?? null) ? $config['columns'] : [] as $column) {
            if (is_array($column) && ($column['field'] ?? null) === 'action') {
                foreach (is_array($column['actions'] ?? null) ? $column['actions'] : [] as $action) {
                    if (($name = StepName::of($action)) !== null) {
                        $names[] = $name;
                    }
                }
            }
        }

        foreach (is_array($config['bulkActions'] ?? null) ? $config['bulkActions'] : [] as $action) {
            if (($name = StepName::of($action)) !== null) {
                $names[] = $name;
            }
        }

        foreach (is_array($config['actions'] ?? null) ? $config['actions'] : [] as $action) {
            if (($name = StepName::of($action)) !== null) {
                $names[] = $name;
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * @param  array<string, mixed>|null  $config
     */
    public static function offersBulkDelete(?array $config): bool
    {
        return ($config[self::BULK_DELETE] ?? false) === true;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    public static function filtersOf(array $config): array
    {
        $fields = [];

        foreach (is_array($config['filters'] ?? null) ? $config['filters'] : [] as $filter) {
            if (is_array($filter) && is_string($filter['field'] ?? null)) {
                $fields[] = $filter['field'];
            }
        }

        return array_values(array_unique($fields));
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, string>
     */
    public static function rangesOf(array $config): array
    {
        $ranges = [];

        foreach (is_array($config['filters'] ?? null) ? $config['filters'] : [] as $filter) {
            if (is_array($filter) && is_string($filter['field'] ?? null) && in_array($filter['type'] ?? null, ListFilter::RANGE_KINDS, true)) {
                $ranges[$filter['field']] = $filter['type'];
            }
        }

        return $ranges;
    }

    public function filtersBy(string $field): bool
    {
        return in_array($field, $this->filters, true) || in_array($field, $this->scopes, true);
    }

    public function sortsBy(string $field): bool
    {
        return in_array($field, $this->shown, true) || $field === $this->defaultSort || $field === $this->reorder;
    }
}
