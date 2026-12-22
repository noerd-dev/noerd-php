<?php

declare(strict_types=1);

namespace Noerd\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Noerd\Models\NoerdTenant;

/**
 * Fired inside the deletion's transaction; delete the rows the database does not cascade.
 */
class TenantDeleting
{
    use Dispatchable;

    public function __construct(public NoerdTenant $tenant) {}
}
