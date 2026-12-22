<?php

declare(strict_types=1);

namespace Noerd\Resources;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Noerd\Services\TenantContextService;

/**
 * A query of the static resource API: the records the person may list, narrowed by the fields of the type.
 */
final class ResourceQuery
{
    private const OPERATORS = ['=', '!=', '<>', '<', '<=', '>', '>=', 'like', 'not like'];

    private ?string $search = null;

    private ?string $view = null;

    /** @var list<array{0: string, 1: string, 2: mixed}> */
    private array $wheres = [];

    /** @var list<array{0: string, 1: list<mixed>}> */
    private array $whereIns = [];

    /** @var list<array{0: string, 1: string}> */
    private array $orders = [];

    private ?int $limit = null;

    public function __construct(
        public readonly string $type,
        private readonly ResourceContext $context,
    ) {}

    /**
     * A list filter of the type narrows by equality like the list does; a readable column by any operator.
     */
    public function where(string $field, mixed $operator, mixed $value = null): self
    {
        [$operator, $value] = func_num_args() === 2 ? ['=', $operator] : [mb_strtolower((string) $operator), $value];

        if (! in_array($operator, self::OPERATORS, true)) {
            throw new InvalidArgumentException("The operator [{$operator}] is not supported.");
        }

        $this->wheres[] = [$field, $operator, $value];

        return $this;
    }

    /**
     * @param  list<mixed>  $values
     */
    public function whereIn(string $field, array $values): self
    {
        $this->whereIns[] = [$field, $values];

        return $this;
    }

    /**
     * Searched like the list of the type searches.
     */
    public function search(string $term): self
    {
        $this->search = $term;

        return $this;
    }

    /**
     * Searches and narrows like that view of the list.
     */
    public function view(string $view): self
    {
        $this->view = $view;

        return $this;
    }

    public function orderBy(string $field, string $direction = 'asc'): self
    {
        $this->orders[] = [$field, mb_strtolower($direction) === 'desc' ? 'desc' : 'asc'];

        return $this;
    }

    public function latest(string $field = 'created_at'): self
    {
        return $this->orderBy($field, 'desc');
    }

    public function limit(int $limit): self
    {
        $this->limit = max(0, $limit);

        return $this;
    }

    /**
     * @return Collection<int, Record>
     */
    public function get(): Collection
    {
        $models = TenantContextService::run($this->context->tenantId, fn(): Collection => $this->builder()->get())->values();
        $values = app(ResourceGateway::class)->valuesOf($this->type, $this->context, $models);

        return $models->map(fn(Model $model, int $index): Record => new Record($this->type, $this->context, $model, $values[$index]));
    }

    public function first(): ?Record
    {
        return (clone $this)->limit(1)->get()->first();
    }

    public function count(): int
    {
        return TenantContextService::run($this->context->tenantId, fn(): int => $this->builder(ordered: false)->count());
    }

    public function exists(): bool
    {
        return TenantContextService::run($this->context->tenantId, fn(): bool => $this->builder(ordered: false)->exists());
    }

    /**
     * The narrowed Eloquent query, for reading what the static API cannot say; never for writing.
     *
     * @return Builder<Model>
     */
    public function builder(bool $ordered = true): Builder
    {
        $gateway = app(ResourceGateway::class);
        $fields = $gateway->queryableFields($this->type, $this->context, $this->view);
        $filters = [];
        $conditions = [];

        foreach ($this->wheres as [$field, $operator, $value]) {
            // A filter skips a null; asked for null, the column must be null.
            if ($operator === '=' && $value !== null && in_array($field, $fields['filters'], true)) {
                $filters[$field] = $value;
            } else {
                $conditions[] = [$this->column($field, $fields['columns']), $operator, $value];
            }
        }

        $query = $gateway->query($this->type, $this->context, $this->search, $filters, $this->view);
        $model = $query->getModel();

        foreach ($conditions as [$column, $operator, $value]) {
            $query->where($this->qualified($model, $column), $operator, $value);
        }

        foreach ($this->whereIns as [$field, $values]) {
            $query->whereIn($this->qualified($model, $this->column($field, $fields['columns'])), $values);
        }

        if ($ordered) {
            foreach ($this->orders as [$field, $direction]) {
                $query->orderBy($this->qualified($model, $this->column($field, $fields['columns'])), $direction);
            }

            $query->orderBy($model->getQualifiedKeyName());
        }

        return $this->limit === null ? $query : $query->limit($this->limit);
    }

    /**
     * @param  list<string>  $columns
     */
    private function column(string $field, array $columns): string
    {
        if ($field === 'id' || in_array($field, $columns, true)) {
            return str_starts_with($field, 'custom_attributes.') ? 'custom_attributes->' . mb_substr($field, 18) : $field;
        }

        throw new InvalidArgumentException("[{$field}] is no field the type [{$this->type}] may be queried by.");
    }

    private function qualified(Model $model, string $column): string
    {
        return $column === 'id' ? $model->getQualifiedKeyName() : $model->qualifyColumn($column);
    }
}
