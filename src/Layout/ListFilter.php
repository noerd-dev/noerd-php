<?php

declare(strict_types=1);

namespace Noerd\Layout;

use Carbon\Carbon;
use Carbon\Exceptions\InvalidFormatException;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Noerd\Resources\ResourceChannelLimits;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceGateway;
use Noerd\Resources\ResourceRegistry;
use Noerd\Resources\TenantRecords;
use Noerd\Services\PicklistRegistryService;

/**
 * One header filter of a list: its dropdown and the constraint it puts on the query.
 *
 * @internal
 */
final class ListFilter
{
    public const KIND_PICKLIST = 'picklist';

    public const KIND_YEARS = 'years';

    public const KIND_RESOURCE = 'resource';

    public const KIND_DATE_FROM = 'dateFrom';

    public const KIND_DATE_UNTIL = 'dateUntil';

    public const KINDS = [self::KIND_PICKLIST, self::KIND_YEARS, self::KIND_RESOURCE, self::KIND_DATE_FROM, self::KIND_DATE_UNTIL];

    public const DATE_KINDS = [self::KIND_DATE_FROM, self::KIND_DATE_UNTIL];

    public const RANGE_KINDS = [...self::DATE_KINDS, self::KIND_YEARS];

    public const DATE_PRESETS = ['today', 'this_week', 'this_month', 'last_month', 'this_quarter', 'last_quarter', 'this_year'];

    /** @var array<string, string>|null */
    private ?array $resolvedOptions = null;

    private ?string $default = null;

    private ?string $modelClass = null;

    /** @var array<string, mixed> */
    private array $scope = [];

    /**
     * @param  array<int|string, mixed>|Closure(?string $modelClass, array<string, mixed> $scope): array<int|string, mixed>  $options
     */
    private function __construct(
        public readonly string $label,
        public readonly string $field,
        public readonly string $kind,
        private readonly array|Closure $options = [],
    ) {}

    /**
     * A dropdown of fixed options, either `value => label` pairs or detail-YAML option rows.
     *
     * @param  array<int|string, mixed>|Closure(?string $modelClass, array<string, mixed> $scope): array<int|string, mixed>  $options
     */
    public static function options(string $label, string $field, array|Closure $options): self
    {
        return new self($label, $field, self::KIND_PICKLIST, $options);
    }

    /**
     * The records of a resource the person may list, named by their title.
     */
    public static function resource(string $label, string $field, string $resource): self
    {
        return new self($label, $field, self::KIND_RESOURCE, function () use ($resource): array {
            $type = app(ResourceRegistry::class)->get($resource);
            $context = ResourceContext::screen()->nested();
            $options = [];

            try {
                $records = app(ResourceGateway::class)->list($resource, $context, ['per_page' => ResourceChannelLimits::maxPerPage($context)]);
            } catch (AuthorizationException) {
                return [];
            }

            foreach ($records->items() as $record) {
                $options[$record->getKey()] = $type->title($record);
            }

            return $options;
        });
    }

    /**
     * The distinct years a date column holds, newest first.
     */
    public static function years(string $label, string $field): self
    {
        return new self($label, $field, self::KIND_YEARS, function (?string $modelClass) use ($field): array {
            if ($modelClass === null) {
                return [];
            }

            $query = app(TenantRecords::class)->scopedQuery($modelClass)->whereNotNull($field);
            $years = $query
                ->selectRaw('DISTINCT ' . self::yearExpression($query, $field) . ' as filter_year')
                ->orderByDesc('filter_year')
                ->pluck('filter_year');

            $options = [];
            foreach ($years as $year) {
                $options[(string) (int) $year] = (string) (int) $year;
            }

            return $options;
        });
    }

    public static function dateFrom(string $label, string $field): self
    {
        return new self($label, $field, self::KIND_DATE_FROM, self::datePresetOptions());
    }

    public static function dateUntil(string $label, string $field): self
    {
        return new self($label, $field, self::KIND_DATE_UNTIL, self::datePresetOptions());
    }

    /**
     * A filter from a list YAML `filters:` entry; its labels are translation keys.
     *
     * @param  array<string, mixed>  $filter
     *
     * @throws InvalidArgumentException
     */
    public static function fromArray(array $filter, ?string $modelClass = null, bool $translate = false): self
    {
        $label = (string) ($filter['label'] ?? '');
        $label = $translate ? __($label) : $label;
        $field = (string) ($filter['field'] ?? '');
        $type = $filter['type'] ?? self::KIND_PICKLIST;

        if (! is_string($type) || ! in_array($type, self::KINDS, true)) {
            $shown = is_string($type) ? $type : get_debug_type($type);

            throw new InvalidArgumentException("Unknown list filter type [{$shown}] on field [{$field}]. Known types: " . implode(', ', self::KINDS) . '.');
        }

        $instance = match ($type) {
            self::KIND_DATE_FROM => self::dateFrom($label, $field),
            self::KIND_DATE_UNTIL => self::dateUntil($label, $field),
            self::KIND_YEARS => self::years($label, $field),
            self::KIND_RESOURCE => self::resource($label, $field, (string) ($filter['resource'] ?? '')),
            default => self::options($label, $field, self::optionsFromArray($filter, $translate)),
        };

        if ($modelClass !== null) {
            $instance->forModel($modelClass);
        }

        if (array_key_exists('default', $filter) && $filter['default'] !== null) {
            $instance->default((string) $filter['default']);
        }

        return $instance;
    }

    /**
     * Narrow a column to the period a date or year filter names; a value it cannot read narrows to nothing.
     *
     * @param  Builder<Model>  $query
     */
    public static function constrain(Builder $query, string $column, string $kind, string $value): void
    {
        if ($kind === self::KIND_YEARS) {
            preg_match('/^\d{4}$/', $value) === 1
                ? $query->where($column, '>=', "{$value}-01-01")->where($column, '<', ((int) $value + 1) . '-01-01')
                : $query->whereRaw('1 = 0');

            return;
        }

        $date = self::resolveDate($value, $kind);

        if ($date === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        $kind === self::KIND_DATE_FROM
            ? $query->where($column, '>=', $date)
            : $query->where($column, '<', Carbon::parse($date)->addDay()->toDateString());
    }

    /**
     * The day a choice names: a period starts with its first day and lasts until its last one.
     */
    public static function resolveDate(string $value, string $kind = self::KIND_DATE_FROM): ?string
    {
        // Carbon would read an empty string as now.
        if (mb_trim($value) === '') {
            return null;
        }

        $today = Carbon::today();

        [$day, $unit] = match ($value) {
            'today' => [$today, 'day'],
            'this_week' => [$today, 'week'],
            'this_month' => [$today, 'month'],
            'last_month' => [$today->subMonthNoOverflow(), 'month'],
            'this_quarter' => [$today, 'quarter'],
            'last_quarter' => [$today->subQuarterNoOverflow(), 'quarter'],
            'this_year' => [$today, 'year'],
            default => [null, null],
        };

        if ($day === null) {
            return self::parseDate($value);
        }

        return ($kind === self::KIND_DATE_UNTIL ? $day->endOf($unit) : $day->startOf($unit))->toDateString();
    }

    /**
     * The value assumed while the filter has no stored selection.
     */
    public function default(?string $value): self
    {
        $this->default = $value;

        return $this;
    }

    public function defaultValue(): ?string
    {
        return $this->default;
    }

    /**
     * The model whose rows the options are built from.
     */
    public function forModel(?string $modelClass): self
    {
        if ($modelClass !== null && $this->modelClass !== $modelClass) {
            $this->modelClass = $modelClass;
            $this->resolvedOptions = null;
        }

        return $this;
    }

    /**
     * The parent the list is tied to; a picklist is called with it.
     *
     * @param  array<string, mixed>  $scope
     */
    public function within(array $scope): self
    {
        if ($this->scope !== $scope) {
            $this->scope = $scope;
            $this->resolvedOptions = null;
        }

        return $this;
    }

    /**
     * @return array<string, string>
     */
    public function resolvedOptions(): array
    {
        if ($this->resolvedOptions !== null) {
            return $this->resolvedOptions;
        }

        $options = $this->options instanceof Closure ? ($this->options)($this->modelClass, $this->scope) : $this->options;

        return $this->resolvedOptions = self::normalizeOptions($options);
    }

    /**
     * @return array{label: string, field: string, type: string, options: array<string, string>}
     */
    public function toArray(): array
    {
        return [
            'label' => $this->label,
            'field' => $this->field,
            'type' => $this->kind,
            'options' => $this->resolvedOptions(),
        ];
    }

    private static function parseDate(string $value): ?string
    {
        try {
            return Carbon::parse($value)->toDateString();
        } catch (InvalidFormatException) {
            return null;
        }
    }

    /**
     * @return array<string, string>
     */
    private static function datePresetOptions(): array
    {
        return [
            'today' => __('Today'),
            'this_week' => __('This Week'),
            'this_month' => __('This Month'),
            'last_month' => __('Last Month'),
            'this_quarter' => __('This Quarter'),
            'last_quarter' => __('Last Quarter'),
            'this_year' => __('This Year'),
        ];
    }

    /**
     * @param  array<string, mixed>  $filter
     * @return array<int|string, mixed>|Closure(?string): array<int|string, mixed>
     */
    private static function optionsFromArray(array $filter, bool $translate): array|Closure
    {
        $provider = OptionSource::picklist($filter);

        if ($provider !== null) {
            return static function (?string $modelClass = null, array $scope = []) use ($provider): array {
                $options = app(PicklistRegistryService::class)->get($provider);

                return $options === null ? [] : (array) $options(null, $scope);
            };
        }

        if (OptionSource::collection($filter) !== null) {
            return static fn(): array => array_column(OptionSource::resolve($filter), 'label', 'value');
        }

        $options = OptionSource::rows($filter) ?? [];

        if (! $translate) {
            return $options;
        }

        $translated = [];
        foreach ($options as $key => $option) {
            if (is_array($option)) {
                $option['label'] = __((string) ($option['label'] ?? $option['value'] ?? ''));
                $translated[$key] = $option;
            } else {
                $translated[$key] = __((string) $option);
            }
        }

        return $translated;
    }

    /**
     * Both option shapes as `value => label`; an empty value is dropped, the label already means "all".
     *
     * @param  array<int|string, mixed>  $options
     * @return array<string, string>
     */
    private static function normalizeOptions(array $options): array
    {
        $normalized = [];

        foreach ($options as $key => $option) {
            if (is_array($option)) {
                $value = (string) ($option['value'] ?? '');
                $label = (string) ($option['label'] ?? $value);
            } else {
                $value = (string) $key;
                $label = (string) $option;
            }

            if ($value === '') {
                continue;
            }

            $normalized[$value] = $label;
        }

        return $normalized;
    }

    /**
     * @param  Builder<Model>  $query
     */
    private static function yearExpression(Builder $query, string $column): string
    {
        $wrapped = $query->getQuery()->getGrammar()->wrap($query->qualifyColumn($column));

        return match ($query->getModel()->getConnection()->getDriverName()) {
            'sqlite' => "CAST(strftime('%Y', {$wrapped}) AS INTEGER)",
            'pgsql' => "EXTRACT(YEAR FROM {$wrapped})::int",
            default => "YEAR({$wrapped})",
        };
    }
}
