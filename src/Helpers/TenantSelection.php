<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Noerd\Data\ProvisioningResult;
use Noerd\Models\NoerdTenant;

/**
 * Resolve `all` or tenant ids and names; names travel between systems, ids do not.
 *
 * @internal
 */
final class TenantSelection
{
    public const ALL = 'all';

    /**
     * @param  string|list<int|string>  $tenants
     * @return list<NoerdTenant>
     */
    public static function resolve(string|array $tenants, ProvisioningResult $result): array
    {
        if ($tenants === self::ALL) {
            return NoerdTenant::query()->orderBy('id')->get()->all();
        }

        $resolved = [];

        foreach ((array) $tenants as $tenant) {
            $found = self::one($tenant, $result);

            if ($found instanceof NoerdTenant && ! array_key_exists((int) $found->id, $resolved)) {
                $resolved[(int) $found->id] = $found;
            }
        }

        return array_values($resolved);
    }

    /**
     * Digits are a tenant id, anything else a tenant name.
     */
    public static function typed(string $tenant): int|string
    {
        return ctype_digit($tenant) ? (int) $tenant : $tenant;
    }

    /**
     * @param  list<string>  $tenants
     */
    public static function isAll(array $tenants): bool
    {
        return in_array(self::ALL, array_map(mb_strtolower(...), $tenants), true);
    }

    /**
     * The tenant of an installation that holds exactly one.
     */
    public static function only(): ?NoerdTenant
    {
        $tenants = NoerdTenant::query()->limit(2)->get();

        return $tenants->count() === 1 ? $tenants->first() : null;
    }

    /**
     * Null (with a notice) when there is none or the name is not unique.
     */
    public static function one(int|string $tenant, ProvisioningResult $result): ?NoerdTenant
    {
        if (is_int($tenant)) {
            return NoerdTenant::query()->find($tenant)
                ?? self::missing($result, "No tenant with id {$tenant} on this system — skipped.");
        }

        $matches = NoerdTenant::query()->where('name', $tenant)->limit(2)->get();

        return match ($matches->count()) {
            0 => self::missing($result, "No tenant named \"{$tenant}\" on this system — skipped."),
            1 => $matches->first(),
            default => self::missing($result, "Several tenants are named \"{$tenant}\" — skipped."),
        };
    }

    private static function missing(ProvisioningResult $result, string $notice): null
    {
        $result->notice($notice);

        return null;
    }
}
