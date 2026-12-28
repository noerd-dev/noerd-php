<?php

declare(strict_types=1);

namespace Noerd\Tests\Support;

/**
 * A model without a table.
 */
class ZzTablelessThing extends ZzGeneratedThing
{
    protected $table = 'zz_no_things';
}
