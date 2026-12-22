<?php

declare(strict_types=1);

namespace Noerd\Tests\Support;

use Noerd\Enums\Profile;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;

/**
 * A member of a fresh tenant under a profile, without any app.
 */
trait CreatesProfileUsers
{
    protected function createNoerdUserWithProfile(?Profile $profile): NoerdUser
    {
        $tenant = NoerdTenant::factory()->create();

        $user = NoerdUser::factory()->create();
        $user->tenants()->attach($tenant->id, ['profile_key' => $profile?->value]);

        $user->selected_tenant_id = $tenant->id;
        TenantHelper::setSelectedTenantId($tenant->id);

        return $user;
    }
}
