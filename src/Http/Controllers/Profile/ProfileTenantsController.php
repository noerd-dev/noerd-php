<?php

declare(strict_types=1);

namespace Noerd\Http\Controllers\Profile;

use Inertia\Inertia;
use Inertia\Response;
use Noerd\Helpers\NoerdAuth;
use Noerd\Services\ProfileRegistryService;

/**
 * Profile area: the tenants the person has access to, read-only.
 *
 * @internal
 */
final class ProfileTenantsController
{
    public function __invoke(ProfileRegistryService $profileRegistryService): Response
    {
        return Inertia::render('noerd/profile/Tenants', [
            'tenants' => fn(): array => NoerdAuth::user()->tenants
                ->map(function ($tenant) use ($profileRegistryService): array {
                    $key = $tenant->pivot->getAttribute('profile_key');

                    return [
                        'id' => (int) $tenant->id,
                        'name' => (string) $tenant->name,
                        'profile' => ($key === null ? null : $profileRegistryService->get((string) $key)) ?? __('No profile'),
                    ];
                })
                ->values()
                ->all(),
        ]);
    }
}
