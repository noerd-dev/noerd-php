<?php

declare(strict_types=1);

namespace Noerd\Tests\Support;

use Noerd\Models\NoerdSettings;
use Noerd\Models\NoerdUser;

/**
 * A signed-in person who reads numbers and dates in a locale of their own, in a tenant with its settings.
 */
trait CreatesReaders
{
    /**
     * @param  array<string, mixed>  $tenantSettings
     */
    protected function actingAsReader(?string $formatLocale = null, array $tenantSettings = []): NoerdUser
    {
        $reader = NoerdUser::factory()->withExampleTenant()->create();

        if ($formatLocale !== null) {
            $reader->setting->update(['format_locale' => $formatLocale]);
        }

        if ($tenantSettings !== []) {
            NoerdSettings::updateForTenant($tenantSettings, (int) $reader->selected_tenant_id);
        }

        $this->actingAs($reader);

        return $reader;
    }
}
