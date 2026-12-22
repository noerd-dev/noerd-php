<?php

declare(strict_types=1);

namespace Noerd\Tests\Support;

use Illuminate\Database\Eloquent\Model;
use Noerd\Traits\BelongsToTenant;

/**
 * The model the generators read the columns of.
 */
class ZzGeneratedThing extends Model
{
    use BelongsToTenant;

    protected $table = 'zz_generated_things';

    protected $guarded = [];

    protected $hidden = ['internal_note'];

    /** SQLite stores JSON as text — the cast tells the generator. */
    protected $casts = ['settings' => 'array'];
}
