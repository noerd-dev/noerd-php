<?php

declare(strict_types=1);

namespace Noerd\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Fired when an account lost its membership in a tenant; the account itself stays.
 */
class TenantMemberRemoved
{
    use Dispatchable;

    public function __construct(public int $tenantId, public int $userId) {}
}
