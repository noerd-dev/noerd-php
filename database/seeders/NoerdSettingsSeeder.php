<?php

declare(strict_types=1);

namespace Noerd\Database\Seeders;

use Noerd\Models\NoerdSettings;

/**
 * Demo data: the system settings of every tenant.
 */
final class NoerdSettingsSeeder extends TenantDemoSeeder
{
    public function seedTenant(int $tenantId): void
    {
        NoerdSettings::updateForTenant([
            'currency' => 'EUR',
            'locale' => 'de-DE',
            'default_language' => 'de',
        ], $tenantId);
    }
}
