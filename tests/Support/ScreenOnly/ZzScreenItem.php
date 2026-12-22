<?php

declare(strict_types=1);

namespace Noerd\Tests\Support\ScreenOnly;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Noerd\Traits\BelongsToTenant;

/**
 * `shout` and `is_open` are computed values no column holds.
 */
class ZzScreenItem extends Model
{
    use BelongsToTenant;

    protected $table = 'zz_screen_items';

    protected $guarded = ['id', 'tenant_id', 'zz_parent_id'];

    protected function shout(): Attribute
    {
        return Attribute::make(get: fn(): string => mb_strtoupper((string) $this->title));
    }

    protected function isOpen(): Attribute
    {
        return Attribute::make(get: fn(): bool => $this->status !== 'done');
    }
}
