<?php

declare(strict_types=1);

namespace Noerd\Tests\Support;

/**
 * A model whose table has nothing but its key.
 */
class ZzEmptyThing extends ZzGeneratedThing
{
    protected $table = 'zz_empty_things';
}
