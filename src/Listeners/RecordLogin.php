<?php

declare(strict_types=1);

namespace Noerd\Listeners;

use Illuminate\Auth\Events\Login;
use Noerd\Helpers\NoerdAuth;
use Noerd\Models\NoerdLogin;
use Noerd\Services\ImpersonationService;

/**
 * Records every successful noerd login, whatever the way in.
 */
class RecordLogin
{
    public function handle(Login $event): void
    {
        if ($event->guard !== NoerdAuth::guardName() || ImpersonationService::isReturning()) {
            return;
        }

        NoerdLogin::create([
            'user_id' => $event->user->getAuthIdentifier(),
            'impersonated_by_id' => ImpersonationService::impersonatorId(),
            'remember' => (bool) $event->remember,
            'created_at' => now(),
        ]);
    }
}
