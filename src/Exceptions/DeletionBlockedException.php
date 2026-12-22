<?php

declare(strict_types=1);

namespace Noerd\Exceptions;

use RuntimeException;

class DeletionBlockedException extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
