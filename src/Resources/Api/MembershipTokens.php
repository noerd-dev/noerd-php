<?php

declare(strict_types=1);

namespace Noerd\Resources\Api;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Noerd\Models\NoerdUser;

/**
 * The REST tokens of the memberships: a token names a person and the tenant they act in. Only its hash is stored.
 */
final class MembershipTokens
{
    public const GUARD = 'noerd-api';

    public const TENANT_ATTRIBUTE = 'noerd.api.membership_tenant_id';

    private const PREFIX = 'noerd_';

    /**
     * Register the guard driver and, unless the host configured it, the guard.
     */
    public static function register(): void
    {
        Auth::viaRequest(self::GUARD, function (Request $request): ?NoerdUser {
            $membership = self::find((string) $request->bearerToken());

            if ($membership === null) {
                return null;
            }

            $request->attributes->set(self::TENANT_ATTRIBUTE, $membership['tenantId']);

            return $membership['user'];
        });

        if (config('auth.guards.' . self::GUARD) === null) {
            config(['auth.guards.' . self::GUARD => ['driver' => self::GUARD]]);
        }
    }

    /**
     * @return array{user: NoerdUser, tenantId: int}|null
     */
    public static function find(string $token): ?array
    {
        if (! str_starts_with($token, self::PREFIX)) {
            return null;
        }

        $membership = DB::table('noerd_tenant_user')->where('api_token', self::hash($token))->first(['user_id', 'tenant_id']);
        $user = $membership === null ? null : NoerdUser::query()->find($membership->user_id);

        return $user instanceof NoerdUser ? ['user' => $user, 'tenantId' => (int) $membership->tenant_id] : null;
    }

    /**
     * Issue a new token for the membership; a former one stops working.
     */
    public static function issue(NoerdUser $user, int $tenantId): ?string
    {
        $token = self::PREFIX . Str::random(48);

        $updated = DB::table('noerd_tenant_user')
            ->where('user_id', $user->getKey())
            ->where('tenant_id', $tenantId)
            ->update(['api_token' => self::hash($token)]);

        return $updated > 0 ? $token : null;
    }

    public static function revoke(NoerdUser $user, int $tenantId): bool
    {
        $membership = DB::table('noerd_tenant_user')->where('user_id', $user->getKey())->where('tenant_id', $tenantId);

        if (! $membership->exists()) {
            return false;
        }

        $membership->update(['api_token' => null]);

        return true;
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
