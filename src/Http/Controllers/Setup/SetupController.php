<?php

declare(strict_types=1);

namespace Noerd\Http\Controllers\Setup;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\NoerdAuth;
use Noerd\Http\FrameAnswer;
use Noerd\Models\NoerdUser;

/**
 * A setup page that is no plain resource; every call proves the administrator again.
 */
abstract class SetupController
{
    /**
     * @param  array<int|string, mixed>  $parameters
     */
    public function callAction(string $method, array $parameters): mixed
    {
        abort_unless(AccessHelper::isAdmin(), 403);

        return $this->{$method}(...array_values($parameters));
    }

    protected function admin(): NoerdUser
    {
        $admin = NoerdAuth::user();
        abort_unless($admin instanceof NoerdUser && AccessHelper::isAdmin($admin), 403);

        return $admin;
    }

    protected function done(Request $request, ?string $message, ?string $redirect = null, bool $close = false): JsonResponse|RedirectResponse
    {
        return FrameAnswer::make($message, $redirect, $close)->respond($request);
    }
}
