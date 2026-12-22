<?php

declare(strict_types=1);

namespace Noerd\Services;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\SchemaColumnCache;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdTenant;
use Noerd\Resources\TenantRecords;

/**
 * Resolve the title of a foreign-key list cell: a registered relation type, then `user_id` to `users.name`, then the raw id.
 */
final class RelationTitleResolverService
{
    /** @var array<string, string|null> */
    private array $titles = [];

    /** @var array<string, string|false> */
    private array $nameColumns = [];

    /** @var array<string, class-string<Model>|null> */
    private array $modelsByTable = [];

    public function __construct(
        private readonly RelationFieldRegistryService $relationFieldRegistryService,
        private readonly RelationTitlesService $relationTitlesService,
    ) {}

    public function title(string $fkColumn, mixed $id): ?string
    {
        if ($id === null || $id === '' || ! str_ends_with($fkColumn, '_id')) {
            return null;
        }

        $key = $this->memoKey($fkColumn, $id);

        return $this->titles[$key] ??= $this->resolve($fkColumn, $id);
    }

    /**
     * @param  array<int, array<string, mixed>>  $columns
     * @param  Collection<int, mixed>|null  $rows
     */
    public function primeColumns(array $columns, ?Collection $rows): void
    {
        if ($rows === null || $rows->isEmpty()) {
            return;
        }

        foreach ($columns as $column) {
            if (($column['type'] ?? null) === 'relationBadge' && isset($column['field'])) {
                $this->prime($column['field'], $rows->map(fn($row) => data_get($row, $column['field']))->all());
            }
        }
    }

    /**
     * Prime the memo for a page of ids with one query per source instead of one per row.
     *
     * @param  array<int, mixed>  $ids
     */
    public function prime(string $fkColumn, array $ids): void
    {
        if (! str_ends_with($fkColumn, '_id')) {
            return;
        }

        $pending = [];
        foreach ($ids as $id) {
            if ($id === null || $id === '' || array_key_exists($this->memoKey($fkColumn, $id), $this->titles)) {
                continue;
            }
            $pending[(string) $id] = $id;
        }

        if ($pending === []) {
            return;
        }

        $base = Str::beforeLast($fkColumn, '_id');
        $resolved = [];

        $type = $this->relationFieldRegistryService->typeForColumn($fkColumn);
        $definition = $type !== null ? $this->relationFieldRegistryService->get($type) : null;
        if ($definition?->modelClass !== null && class_exists($definition->modelClass) && AccessHelper::canReadObject($definition->modelClass)) {
            foreach (app(TenantRecords::class)->relatedQuery($definition->modelClass)->findMany(array_values($pending)) as $model) {
                $title = $this->relationTitlesService->title($definition, $model);
                if ($title !== '') {
                    $resolved[(string) $model->getKey()] = $title;
                }
            }
        }

        $remaining = array_diff_key($pending, $resolved);
        if ($remaining !== []) {
            $table = $this->conventionTable($base);
            $nameColumn = $this->nameColumn($table);
            $query = $nameColumn !== false ? $this->scopedQuery($table) : null;
            if ($query !== null) {
                $names = $query
                    ->whereIn('id', array_values($remaining))
                    ->pluck($nameColumn, 'id');
                foreach ($names as $id => $name) {
                    if (is_string($name) && mb_trim($name) !== '') {
                        $resolved[(string) $id] = $name;
                    }
                }
            }
        }

        foreach ($pending as $idKey => $id) {
            $this->titles[$this->memoKey($fkColumn, $id)] = $resolved[$idKey] ?? (string) $id;
        }
    }

    /**
     * The convention lookup is an unscoped read: a memoized title must never reach another tenant.
     */
    private function memoKey(string $fkColumn, mixed $id): string
    {
        return (TenantHelper::currentTenantId() ?? 0) . '|' . $fkColumn . '|' . $id;
    }

    private function resolve(string $fkColumn, mixed $id): string
    {
        $base = Str::beforeLast($fkColumn, '_id');

        $type = $this->relationFieldRegistryService->typeForColumn($fkColumn);
        $definition = $type !== null ? $this->relationFieldRegistryService->get($type) : null;
        if ($definition !== null && AccessHelper::canReadObject($definition->modelClass)) {
            $title = $this->relationTitlesService->titleForValue($definition, $id);
            if ($title !== '') {
                return $title;
            }
        }

        $table = $this->conventionTable($base);
        $nameColumn = $this->nameColumn($table);
        $query = $nameColumn !== false ? $this->scopedQuery($table) : null;
        if ($query !== null) {
            $name = $query->where('id', $id)->value($nameColumn);
            if (is_string($name) && mb_trim($name) !== '') {
                return $name;
            }
        }

        return (string) $id;
    }

    /**
     * `tenant_id` names the core's `noerd_tenants`.
     */
    private function conventionTable(string $base): string
    {
        return $base === 'tenant' ? (new NoerdTenant())->getTable() : Str::plural($base);
    }

    /**
     * Never cross the tenant boundary or a read permission: a table without model or tenant_id is never read.
     *
     * @return Builder|EloquentBuilder<covariant Model>|null
     */
    private function scopedQuery(string $table): Builder|EloquentBuilder|null
    {
        // Only tenants the user may work in, never an arbitrary tenant by id.
        if ($table === (new NoerdTenant())->getTable()) {
            return NoerdAuth::user() === null ? null : app(TenantRecords::class)->relatedQuery(NoerdTenant::class);
        }

        $modelClass = $this->modelForTable($table);

        if ($modelClass !== null) {
            return AccessHelper::canReadObject($modelClass) ? app(TenantRecords::class)->relatedQuery($modelClass) : null;
        }

        $tenantId = TenantHelper::currentTenantId();

        if ($tenantId === null || ! SchemaColumnCache::hasColumn($table, 'tenant_id')) {
            return null;
        }

        return DB::table($table)->where('tenant_id', $tenantId);
    }

    /**
     * A morph-map entry wins, then the convention `customers` to `App\Models\Customer`.
     *
     * @return class-string<Model>|null
     */
    private function modelForTable(string $table): ?string
    {
        if (array_key_exists($table, $this->modelsByTable)) {
            return $this->modelsByTable[$table];
        }

        foreach (Relation::morphMap() as $class) {
            if (! is_string($class) || ! class_exists($class) || ! is_subclass_of($class, Model::class)) {
                continue;
            }

            if ((new $class())->getTable() === $table) {
                return $this->modelsByTable[$table] = $class;
            }
        }

        $candidate = 'App\\Models\\' . Str::studly(Str::singular($table));

        if (class_exists($candidate) && is_subclass_of($candidate, Model::class) && (new $candidate())->getTable() === $table) {
            return $this->modelsByTable[$table] = $candidate;
        }

        return $this->modelsByTable[$table] = null;
    }

    private function nameColumn(string $table): string|false
    {
        return $this->nameColumns[$table]
            ??= (Schema::hasTable($table) && Schema::hasColumn($table, 'name')) ? 'name' : false;
    }
}
