<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Route;
use Noerd\Exceptions\MissingResourceContextException;
use Noerd\Http\ResourceRoutes;
use Noerd\Presenters\LinkResolver;
use Noerd\Resources\ResourceGateway;
use Noerd\Resources\ResourceRefusedException;
use Noerd\Resources\ResourceRegistry;
use Noerd\Rules\PicksOfferedRecords;
use Noerd\Services\ResourceContextService;
use Throwable;

/**
 * The field type `pickMany`: several records of another resource, kept as their ids and picked in its list.
 *
 * @internal
 */
final class PickManyField
{
    /** The value is a list of ids; no column holds one. */
    public const SPEC = ['type' => 'map', 'nullable' => true];

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $record
     * @return array{rows: list<array{id: int|string, title: string}>, pickerUrl: string|null, titleField: string|null}
     */
    public static function resolve(array $field, array $record = []): array
    {
        $resource = self::resource($field);
        $filters = self::filters($field, $record);
        $ids = self::ids(data_get($record, is_string($field['field'] ?? null) ? $field['field'] : ''));
        $titles = $resource === null ? [] : self::titles($resource, $ids, $filters);
        $rows = [];

        foreach ($ids as $id) {
            if (isset($titles[(string) $id])) {
                $rows[] = ['id' => $id, 'title' => $titles[(string) $id]];
            }
        }

        return [
            'rows' => $rows,
            'pickerUrl' => $resource === null || ($field['readOnly'] ?? false) === true ? null : self::pickerUrl($resource, $filters),
            'titleField' => $resource === null ? null : self::titleField($resource),
        ];
    }

    /**
     * Every id picked now must name a record of the resource the person may read within the `filters:` of the record
     * as it is saved; one stored before may stay.
     *
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $record
     * @return list<mixed>
     */
    public static function rules(array $field, mixed $storedValue = null, array $record = []): array
    {
        return ['array', new PicksOfferedRecords($field, array_map('strval', self::ids($storedValue)), $record)];
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  list<string>  $stored
     * @param  array<string, mixed>  $record
     */
    public static function check(array $field, mixed $value, array $stored, array $record, Closure $fail): void
    {
        if (! is_array($value)) {
            return;
        }

        if (array_filter($value, fn(mixed $id): bool => ! is_int($id) && ! (is_string($id) && $id !== '')) !== []) {
            $fail(__('A chosen record does not exist.'));

            return;
        }

        $added = array_values(array_diff(array_map('strval', self::ids($value)), $stored));

        if ($added === []) {
            return;
        }

        $resource = self::resource($field);
        $found = $resource === null ? [] : self::titles($resource, $added, self::filters($field, $record));

        if (count($found) !== count($added)) {
            $fail(__('A chosen record does not exist.'));
        }
    }

    /**
     * @return list<int|string>
     */
    public static function ids(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $ids = [];

        foreach ($value as $id) {
            if (is_int($id) || (is_string($id) && $id !== '')) {
                $ids[(string) $id] = is_string($id) && ctype_digit($id) ? (int) $id : $id;
            }
        }

        return array_values($ids);
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private static function resource(array $field): ?string
    {
        $resource = $field['resource'] ?? null;

        return is_string($resource) && $resource !== '' && app(ResourceRegistry::class)->has($resource) ? $resource : null;
    }

    /**
     * The list parameters of `filters:`: a value, or `$field` of the record; an empty one is left out.
     *
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private static function filters(array $field, array $record): array
    {
        $filters = is_array($field['filters'] ?? null) ? $field['filters'] : [];

        return array_filter(LinkResolver::arguments($filters, $record), fn(mixed $value): bool => $value !== null && $value !== '');
    }

    /**
     * The titles of the records among the ids the person may list, by id.
     *
     * @param  list<int|string>  $ids
     * @param  array<string, mixed>  $filters
     * @return array<string, string>
     */
    private static function titles(string $resource, array $ids, array $filters): array
    {
        if ($ids === []) {
            return [];
        }

        try {
            $context = app(ResourceContextService::class)->current($resource)->nested();
            $definition = app(ResourceRegistry::class)->get($resource);
            $titles = [];

            foreach (app(ResourceGateway::class)->query($resource, $context, filters: $filters)->whereKey($ids)->get() as $model) {
                $titles[(string) $model->getKey()] = $definition->title($model);
            }

            return $titles;
        } catch (AuthorizationException|ResourceRefusedException|MissingResourceContextException) {
            return [];
        } catch (Throwable $exception) {
            report($exception);

            return [];
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private static function pickerUrl(string $resource, array $filters): ?string
    {
        $base = ResourceRoutes::baseOf($resource);

        return $base !== null && Route::has("{$base}.index") ? LinkResolver::url("{$base}.index", [...$filters, 'select' => 'many']) : null;
    }

    private static function titleField(string $resource): ?string
    {
        $column = app(ResourceRegistry::class)->get($resource)->titleColumn();

        return is_string($column['field'] ?? null) ? $column['field'] : null;
    }
}
