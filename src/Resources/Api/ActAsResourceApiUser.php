<?php

declare(strict_types=1);

namespace Noerd\Resources\Api;

use Illuminate\Http\Request;
use Noerd\Data\ActingUser;
use Noerd\Middleware\ActsAsUser;
use Symfony\Component\HttpFoundation\Response;

/**
 * Makes the person behind the API token the noerd user of the request, in the token's tenant.
 */
final class ActAsResourceApiUser extends ActsAsUser
{
    protected function resolve(Request $request): ActingUser|Response
    {
        $user = self::signedInUser($request->user());

        if ($user === null) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        // A guard that already holds the person did not run for this request: the tenant still comes from the token.
        $tenantId = (int) ($request->attributes->get(MembershipTokens::TENANT_ATTRIBUTE)
            ?? MembershipTokens::find((string) $request->bearerToken())['tenantId']
            ?? 0);

        if ($tenantId === 0 || ! $user->canAccessTenant($tenantId)) {
            return response()->json(['message' => __('Select a tenant in the application first.')], 403);
        }

        return new ActingUser($user, $tenantId, $user->locale);
    }
}
