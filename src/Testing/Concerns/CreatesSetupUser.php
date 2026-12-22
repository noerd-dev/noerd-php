<?php

declare(strict_types=1);

namespace Noerd\Testing\Concerns;

use Noerd\Enums\Profile;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdLanguage;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;

/**
 * An admin of a fresh tenant with the setup app selected; the test binds the database trait itself.
 */
trait CreatesSetupUser
{
    /**
     * @return array{user: NoerdUser, tenant: NoerdTenant}
     */
    protected function createUserWithSetupAccess(): array
    {
        $tenant = NoerdTenant::factory()->create();
        NoerdLanguage::ensureDefaultLanguagesForTenant($tenant->id);

        $user = NoerdUser::factory()->create([
            'selected_tenant_id' => $tenant->id,
        ]);
        $tenant->addMember($user, Profile::Admin->value);

        TenantHelper::setSelectedTenantId($tenant->id);
        TenantHelper::setSelectedApp('SETUP');

        return ['user' => $user, 'tenant' => $tenant];
    }
}
