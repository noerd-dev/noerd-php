<?php

declare(strict_types=1);

namespace Noerd\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Fired inside the new tenant's context, after its default languages and countries exist.
 */
class TenantCreated
{
    use Dispatchable;

    public function __construct(public int $tenantId) {}
}
