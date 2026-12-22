<?php

declare(strict_types=1);

namespace Noerd\Resources;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The page size and rate limit of a channel of the ResourceGateway.
 */
final class ResourceChannelLimits
{
    public const API_LIMITER = 'noerd-resources-api';

    private const FALLBACK_MAX_PER_PAGE = 100;

    /** The limits of a channel the host's config/noerd.php does not name yet. */
    private const DEFAULTS = [
        ResourceContext::API => ['rate_limit_per_ip' => 3000],
        ResourceContext::AGENT => ['max_per_page' => 50, 'rate_limit' => 120],
    ];

    public static function maxPerPage(ResourceContext $context): int
    {
        return self::maxPerPageOf($context->channel);
    }

    public static function maxPerPageOf(string $channel): int
    {
        $limit = self::setting($channel, 'max_per_page');

        return is_numeric($limit) && (int) $limit > 0 ? (int) $limit : self::FALLBACK_MAX_PER_PAGE;
    }

    public static function ratePerMinute(string $channel): ?int
    {
        $limit = self::setting($channel, 'rate_limit');

        return is_numeric($limit) && (int) $limit > 0 ? (int) $limit : null;
    }

    /**
     * Count one call of the person in the tenant, false once the limit is used up.
     */
    public static function attempt(string $channel, ResourceContext $context): bool
    {
        $perMinute = self::ratePerMinute($channel);

        if ($perMinute === null) {
            return true;
        }

        return RateLimiter::attempt(
            self::key($channel, $context->user?->getKey(), $context->tenantId),
            $perMinute,
            fn(): bool => true,
        );
    }

    /**
     * Count one request of the address to the REST API, false once the limit is used up.
     */
    public static function attemptFrom(string $ip): bool
    {
        $limit = self::setting(ResourceContext::API, 'rate_limit_per_ip');

        return ! is_numeric($limit) || (int) $limit <= 0
            || RateLimiter::attempt(self::key(ResourceContext::API, 'ip', $ip), (int) $limit, fn(): bool => true);
    }

    /**
     * The throttle runs before ActAsResourceApiUser, so the key reads the token's own person and tenant.
     */
    public static function registerApiLimiter(): void
    {
        RateLimiter::for(self::API_LIMITER, function (Request $request): Limit {
            $perMinute = self::ratePerMinute(ResourceContext::API);
            $key = self::key(ResourceContext::API, $request->user()?->getAuthIdentifier() ?? $request->ip(), $request->attributes->get(Api\MembershipTokens::TENANT_ATTRIBUTE));

            return $perMinute === null ? Limit::none() : Limit::perMinute($perMinute)->by($key);
        });
    }

    private static function setting(string $channel, string $key): mixed
    {
        $channels = config('noerd.resources.channels');

        return is_array($channels) && is_array($channels[$channel] ?? null) && array_key_exists($key, $channels[$channel])
            ? $channels[$channel][$key]
            : (self::DEFAULTS[$channel][$key] ?? null);
    }

    private static function key(string $channel, mixed $person, mixed $tenantId): string
    {
        return 'noerd-resources:' . $channel . ':' . $person . ':' . $tenantId;
    }
}
