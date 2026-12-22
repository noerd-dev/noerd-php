<?php

declare(strict_types=1);

namespace Noerd\Traits;

use Illuminate\Database\Eloquent\Builder;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\NoerdAuth;

/**
 * Opt-in read guard: every query on the model yields nothing while the signed-in user may not read it.
 */
trait GuardedByObjectPermission
{
    public const OBJECT_READ_GUARD_SCOPE = 'noerdObjectReadGuard';

    public static function bootGuardedByObjectPermission(): void
    {
        static::addGlobalScope(self::OBJECT_READ_GUARD_SCOPE, function (Builder $builder): void {
            if (NoerdAuth::user() !== null && ! AccessHelper::canReadObject(static::class)) {
                $builder->whereRaw('1 = 0');
            }
        });
    }
}
