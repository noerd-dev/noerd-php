<?php

declare(strict_types=1);

namespace Noerd\Services;

use Illuminate\Database\Eloquent\Model;
use Noerd\Data\RelationFieldDefinition;
use Noerd\Helpers\DisplayValue;
use Noerd\Resources\ResourceRegistry;
use Noerd\Resources\TenantRecords;

/**
 * The title and the record a relation field shows for a stored key.
 *
 * @internal
 */
final class RelationTitlesService
{
    public function __construct(
        private readonly TenantRecords $tenantRecords,
        private readonly ResourceRegistry $resourceRegistry,
    ) {}

    public function titleForValue(RelationFieldDefinition $definition, mixed $value): string
    {
        return $this->forValue($definition, $value)['title'];
    }

    /**
     * A key of another tenant names nothing.
     *
     * @return array{title: string, record: array<string, mixed>|null}
     */
    public function forValue(RelationFieldDefinition $definition, mixed $value): array
    {
        $nothing = ['title' => '', 'record' => null];

        // Only a single key names a record: find() with a list would answer a collection.
        if ((! is_int($value) && ! is_string($value)) || $value === '') {
            return $nothing;
        }

        if (! $definition->modelClass || ! class_exists($definition->modelClass)) {
            return $nothing;
        }

        $model = $this->tenantRecords->relatedQuery($definition->modelClass)->find($value);
        if (! $model) {
            return $nothing;
        }

        $record = [];
        foreach ($definition->recordFields as $field) {
            $record[$field] = data_get($model, $field);
        }

        return ['title' => $this->title($definition, $model), 'record' => $definition->recordFields === [] ? null : $record];
    }

    public function title(RelationFieldDefinition $definition, mixed $model): string
    {
        if ($definition->titleResolver) {
            return DisplayValue::normalize(($definition->titleResolver)($model));
        }

        $resource = $model instanceof Model ? $this->resourceRegistry->forModel($model::class) : null;

        return $resource !== null ? $resource->title($model) : DisplayValue::normalize(data_get($model, 'name'));
    }

    public function pickedTitleField(RelationFieldDefinition $definition): ?string
    {
        if ($definition->titleField !== null || $definition->titleResolver !== null || $definition->modelClass === null) {
            return $definition->titleField;
        }

        $column = $this->resourceRegistry->forModel($definition->modelClass)?->titleColumn();

        return is_string($column['field'] ?? null) ? $column['field'] : null;
    }
}
