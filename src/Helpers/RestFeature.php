<?php

declare(strict_types=1);

namespace Noerd\Helpers;

final class RestFeature
{
    public const string NAME = 'restApi';

    /**
     * A missing switch counts as on.
     */
    public static function enabled(): bool
    {
        return (bool) config('noerd.resources.api.enabled', true);
    }
}
