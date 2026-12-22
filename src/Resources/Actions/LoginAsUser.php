<?php

declare(strict_types=1);

namespace Noerd\Resources\Actions;

use Illuminate\Database\Eloquent\Model;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\NoerdAuth;
use Noerd\Models\NoerdUser;
use Noerd\Resources\Action;
use Noerd\Resources\Core\NoerdUserResource;
use Noerd\Resources\ResourceContext;
use Noerd\Services\ImpersonationService;

/**
 * "Login as user" in the selected tenant; screen only, as REST and MCP hold no session to hand over.
 */
final class LoginAsUser extends Action
{
    protected string $resource = NoerdUserResource::class;

    protected bool|string $confirm = 'Do you really want to log in as this user?';

    protected ?array $channels = [ResourceContext::SCREEN];

    public function description(): string
    {
        return 'Signs the administrator in as this account in the selected tenant, until they stop.';
    }

    public function unavailable(?Model $record): ?string
    {
        return ImpersonationService::enabled() ? null : __('Signing in as another user is switched off.');
    }

    public function handle(NoerdUser $user): void
    {
        $impersonator = NoerdAuth::user();
        $tenantId = $impersonator instanceof NoerdUser ? ImpersonationService::tenantFor($impersonator, $user) : null;

        if ($tenantId === null || ! AccessHelper::canAccessTenant($tenantId, $user)) {
            $this->answer(__('This user does not belong to the selected tenant. Select one of their tenants to sign in as them.'));

            return;
        }

        ImpersonationService::start($user, $tenantId);
        $this->answer(url: route('noerd.apps', absolute: false));
    }
}
