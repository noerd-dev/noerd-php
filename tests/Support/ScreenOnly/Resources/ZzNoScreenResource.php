<?php

declare(strict_types=1);

namespace Noerd\Tests\Support\ScreenOnly\Resources;

use Noerd\Resources\Resource;
use Noerd\Tests\Support\ScreenOnly\ZzScreenItem;

/**
 * A resource class that names no screen.
 */
class ZzNoScreenResource extends Resource
{
    public static function model(): string
    {
        return ZzScreenItem::class;
    }
}
