<?php

declare(strict_types=1);

namespace Noerd\Tests\Support\StringKeys;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Noerd\Traits\BelongsToTenant;

class ZzUlidNote extends Model
{
    use BelongsToTenant;
    use HasUlids;

    protected $table = 'zz_ulid_notes';

    protected $guarded = ['id', 'tenant_id'];
}
