<?php

declare(strict_types=1);

namespace Noerd\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A tenant app was newly assigned to a tenant.
 */
class TenantAppAssigned
{
    use Dispatchable;

    /**
     * @param  string  $appName  noerd_apps.name as stored (canonically uppercase)
     */
    public function __construct(public int $tenantId, public string $appName) {}
}
