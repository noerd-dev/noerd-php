<?php

declare(strict_types=1);

namespace Noerd\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Noerd\Helpers\SetupFieldTypeConverter;
use Noerd\Services\SetupCollectionService;
use Noerd\Services\TenantContextService;
use Noerd\Traits\NoerdModel;

/**
 * @property array<string, mixed>|null $data
 */
class NoerdCollectionEntry extends Model
{
    use NoerdModel;

    protected $guarded = ['id'];

    /**
     * @return BelongsTo<NoerdCollection, $this>
     */
    public function collection(): BelongsTo
    {
        return $this->belongsTo(NoerdCollection::class, 'collection_id');
    }

    protected static function booted(): void
    {
        // Convert in the entry's own tenant: seeders and migrations save without a signed-in user.
        static::saving(function (NoerdCollectionEntry $entry): void {
            $convert = function () use ($entry): void {
                if ($entry->collection) {
                    $collectionKey = mb_strtolower($entry->collection->collection_key);

                    if ($entry->data) {
                        $entry->data = SetupFieldTypeConverter::convertCollectionData($entry->data, $collectionKey);
                    }
                }
            };

            $entry->tenant_id ? TenantContextService::run((int) $entry->tenant_id, $convert) : $convert();
        });

        // The picklist options are memoized per request.
        static::saved(static function (): void {
            SetupCollectionService::clearSelectOptionsCache();
        });
        static::deleted(static function (): void {
            SetupCollectionService::clearSelectOptionsCache();
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'data' => 'array',
        ];
    }
}
