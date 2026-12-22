<?php

declare(strict_types=1);

namespace Noerd\Resources;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * What another module adds to a resource it does not own; every method has an empty default.
 */
abstract class ResourceExtension
{
    /**
     * Whether the extension counts in the tenant of the call.
     */
    public function appliesTo(): bool
    {
        return true;
    }

    /**
     * Further input fields of create and update.
     *
     * @return list<Field>
     */
    public function fields(): array
    {
        return [];
    }

    /**
     * The extension's fields in the read shape.
     *
     * @return array<string, mixed>
     */
    public function values(Model $record): array
    {
        return Resource::readFields($this->fields(), $record, fn(Model $record, string $name): mixed => data_get($record, $name));
    }

    /**
     * Select the extension's computed fields, e.g. as a subselect.
     *
     * @param  Builder<Model>  $query
     */
    public function query(Builder $query): void {}

    /**
     * Order the list by one of the extension's fields; false leaves the order to the resource.
     *
     * @param  Builder<Model>  $query
     */
    public function order(Builder $query, string $field, string $direction): bool
    {
        return false;
    }

    /**
     * Why the record must not be deleted, or null.
     */
    public function deletionBlocker(Model $record): ?string
    {
        return null;
    }

    /**
     * Runs inside the transaction after the resource created or updated the record.
     *
     * @param  array<string, mixed>  $data
     */
    public function saved(Model $record, array $data): void {}
}
