<?php

declare(strict_types=1);

namespace Noerd\Resources;

use Illuminate\Database\Eloquent\Model;

/**
 * A resource that writes straight to the model; `custom_attributes` are merged key by key.
 */
abstract class ModelResource extends Resource
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function performCreate(array $data): Model
    {
        $modelClass = $this->modelClass();
        $record = new $modelClass();

        $record->forceFill($this->writable($record, $data))->save();

        return $record;
    }

    public function performUpdate(Model $record, array $data): Model
    {
        $record->forceFill($this->writable($record, $data))->save();

        return $record;
    }

    public function performDelete(Model $record): void
    {
        $record->delete();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function writable(Model $record, array $data): array
    {
        unset($data['id']);

        // The tenant of a record is never client input.
        if ($this->belongsToTenant()) {
            unset($data['tenant_id']);
        }

        if (array_key_exists('custom_attributes', $data)) {
            $data['custom_attributes'] = array_merge(
                is_array($record->custom_attributes ?? null) ? $record->custom_attributes : [],
                is_array($data['custom_attributes']) ? $data['custom_attributes'] : [],
            );
        }

        return $data;
    }
}
