<?php

declare(strict_types=1);

namespace Noerd\Resources\Gateway;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;
use Noerd\Resources\ResourceLayout;
use Noerd\Resources\ResourceRefusedException;
use Throwable;

/**
 * Turns a violated constraint of the record's own table into a refusal; any other database error stays one.
 *
 * @internal
 */
final class DatabaseRefusal
{
    private const FOREIGN_KEY_CODES = [1216, 1217, 1451, 1452];

    /**
     * @template TResult
     *
     * @param  array<string, mixed>  $data
     * @param  Closure(): TResult  $write
     * @return TResult
     *
     * @throws Throwable
     */
    public static function whileWriting(ResourceCall $call, ResourceLayout $layout, array $data, bool $creating, Closure $write): mixed
    {
        try {
            return $write();
        } catch (QueryException $exception) {
            $columns = self::violatedColumns(self::modelOf($call), $exception, $data);

            throw $columns === null ? $exception : self::refusal($layout, $exception, $columns, $creating);
        }
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $delete
     * @return TResult
     *
     * @throws Throwable
     */
    public static function whileDeleting(ResourceCall $call, Closure $delete): mixed
    {
        try {
            return $delete();
        } catch (QueryException $exception) {
            throw self::isForeignKey($exception) && self::concernsTable(self::modelOf($call), $exception, 'delete from')
                ? new ResourceRefusedException(__('Other records still use this entry, so it cannot be deleted.'), previous: $exception)
                : $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<string>|null
     */
    private static function violatedColumns(Model $model, QueryException $exception, array $data): ?array
    {
        if (! self::concernsTable($model, $exception, 'insert into', 'update')) {
            return null;
        }

        return match (true) {
            $exception instanceof UniqueConstraintViolationException => self::uniqueColumns($model, $exception),
            self::isForeignKey($exception) => self::missingReferences($model, $data),
            default => null,
        };
    }

    /**
     * @param  list<string>  $columns
     */
    private static function refusal(ResourceLayout $layout, QueryException $exception, array $columns, bool $creating): ValidationException|ResourceRefusedException
    {
        $unique = $exception instanceof UniqueConstraintViolationException;
        $errors = [];

        foreach ($columns as $column) {
            if ($layout->offers($column, $creating) && ! $layout->isReadonly($column)) {
                $errors[$column] = __($unique ? 'validation.unique' : 'validation.exists', ['attribute' => $layout->labels[$column] ?? str_replace('_', ' ', $column)]);
            }
        }

        if ($errors !== []) {
            return ValidationException::withMessages($errors);
        }

        // Nothing the person entered explains it, so the installation has to look.
        report($exception);

        return new ResourceRefusedException($unique
            ? __('The record could not be saved: a value that must be unique exists already.')
            : __('The record could not be saved: it refers to a record that does not exist.'), previous: $exception);
    }

    /**
     * MySQL names the index only.
     *
     * @return list<string>
     */
    private static function uniqueColumns(Model $model, UniqueConstraintViolationException $exception): array
    {
        if ($exception->columns !== []) {
            return $exception->columns;
        }

        $name = str($exception->index ?? '')->afterLast('.')->toString();

        foreach ($model->getConnection()->getSchemaBuilder()->getIndexes($model->getTable()) as $index) {
            if (strcasecmp($index['name'], $name) === 0) {
                return $index['columns'];
            }
        }

        return [];
    }

    /**
     * No driver names the column of a violated foreign key in the same way, so the sent ones are looked up.
     *
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    private static function missingReferences(Model $model, array $data): array
    {
        $connection = $model->getConnection();
        $missing = [];

        foreach ($connection->getSchemaBuilder()->getForeignKeys($model->getTable()) as $key) {
            $column = $key['columns'][0];
            $value = $data[$column] ?? null;

            if (count($key['columns']) === 1 && is_scalar($value)
                && $connection->table($key['foreign_table'])->where($key['foreign_columns'][0], $value)->doesntExist()) {
                $missing[] = $column;
            }
        }

        return $missing;
    }

    private static function isForeignKey(QueryException $exception): bool
    {
        return (string) $exception->getCode() === '23503'
            || in_array($exception->errorInfo[1] ?? null, self::FOREIGN_KEY_CODES, true)
            || str_contains($exception->getMessage(), 'FOREIGN KEY constraint failed');
    }

    private static function concernsTable(Model $model, QueryException $exception, string ...$statements): bool
    {
        /** @var Connection $connection */
        $connection = $model->getConnection();
        $table = $connection->getQueryGrammar()->wrapTable($model->getTable());

        return array_any($statements, fn(string $statement): bool => str_starts_with($exception->getSql(), "{$statement} {$table} "));
    }

    private static function modelOf(ResourceCall $call): Model
    {
        $modelClass = $call->resource->modelClass();

        return new $modelClass();
    }
}
