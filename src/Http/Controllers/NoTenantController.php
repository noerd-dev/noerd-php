<?php

declare(strict_types=1);

namespace Noerd\Http\Controllers;

use Inertia\Inertia;
use Inertia\Response;

/**
 * @internal
 */
final class NoTenantController
{
    public function __invoke(): Response
    {
        return Inertia::render('noerd/NoTenant', [
            'logoutUrl' => route('noerd.logout', absolute: false),
        ]);
    }
}
