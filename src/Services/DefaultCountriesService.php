<?php

declare(strict_types=1);

namespace Noerd\Services;

use Noerd\Models\NoerdCollection;
use Noerd\Models\NoerdCollectionEntry;

/**
 * Seeds the default countries of a tenant; idempotent, so tenant edits survive.
 *
 * @internal
 */
final class DefaultCountriesService
{
    public const COUNTRIES = [
        ['code' => 'DE', 'de' => 'Deutschland', 'en' => 'Germany'],
        ['code' => 'AT', 'de' => 'Österreich', 'en' => 'Austria'],
        ['code' => 'CH', 'de' => 'Schweiz', 'en' => 'Switzerland'],
        ['code' => 'NL', 'de' => 'Niederlande', 'en' => 'Netherlands'],
        ['code' => 'BE', 'de' => 'Belgien', 'en' => 'Belgium'],
        ['code' => 'LU', 'de' => 'Luxemburg', 'en' => 'Luxembourg'],
        ['code' => 'FR', 'de' => 'Frankreich', 'en' => 'France'],
        ['code' => 'IT', 'de' => 'Italien', 'en' => 'Italy'],
        ['code' => 'ES', 'de' => 'Spanien', 'en' => 'Spain'],
        ['code' => 'PL', 'de' => 'Polen', 'en' => 'Poland'],
        ['code' => 'CZ', 'de' => 'Tschechien', 'en' => 'Czech Republic'],
        ['code' => 'GB', 'de' => 'Vereinigtes Königreich', 'en' => 'United Kingdom'],
        ['code' => 'US', 'de' => 'Vereinigte Staaten', 'en' => 'United States'],
    ];

    public static function ensureForTenant(int $tenantId): void
    {
        TenantContextService::run($tenantId, function () use ($tenantId): void {
            $collection = NoerdCollection::query()->ofTenant($tenantId)->firstOrCreate(
                [
                    'tenant_id' => $tenantId,
                    'collection_key' => 'COUNTRIES',
                ],
                [
                    'name' => 'Countries',
                ],
            );

            $entries = NoerdCollectionEntry::query()
                ->ofTenant($tenantId)
                ->where('collection_id', $collection->id)
                ->get();

            foreach (self::COUNTRIES as $position => $country) {
                $existing = $entries->first(function (NoerdCollectionEntry $entry) use ($country): bool {
                    if (($entry->data['code'] ?? null) === $country['code']) {
                        return true;
                    }

                    $names = (array) ($entry->data['name'] ?? []);

                    return in_array($country['en'], $names, true) || in_array($country['de'], $names, true);
                });

                if ($existing) {
                    if (($existing->data['code'] ?? null) !== $country['code']) {
                        $existing->update(['data' => array_merge($existing->data ?? [], ['code' => $country['code']])]);
                    }

                    continue;
                }

                NoerdCollectionEntry::query()->create([
                    'tenant_id' => $tenantId,
                    'collection_id' => $collection->id,
                    'data' => [
                        'name' => ['de' => $country['de'], 'en' => $country['en']],
                        'code' => $country['code'],
                    ],
                    'sort_order' => $position,
                ]);
            }
        });
    }
}
