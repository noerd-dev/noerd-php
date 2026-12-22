<?php

declare(strict_types=1);

namespace Noerd\Tests\Support\GatewaySteps;

use Illuminate\Database\Eloquent\Model;
use Noerd\Traits\BelongsToTenant;

class ZzGatewayNote extends Model
{
    use BelongsToTenant;

    protected $table = 'zz_gateway_notes';

    protected $guarded = [];

    protected $casts = ['custom_attributes' => 'array'];
}
