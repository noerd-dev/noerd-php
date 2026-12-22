<?php

declare(strict_types=1);

namespace Noerd\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Noerd\Traits\NoerdModel;

class NoerdCollection extends Model
{
    use NoerdModel;

    protected $guarded = ['id'];

    /**
     * @return HasMany<NoerdCollectionEntry, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(NoerdCollectionEntry::class, 'collection_id')->orderBy('sort_order');
    }
}
