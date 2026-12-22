<?php

declare(strict_types=1);

namespace Noerd\Tests\Support;

use Noerd\Models\NoerdUser;

/**
 * A host's own account model on the noerd guard, without a username column.
 */
class ZzConsoleUser extends NoerdUser
{
    protected $table = 'zz_console_users';
}
