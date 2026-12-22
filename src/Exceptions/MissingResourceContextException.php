<?php

declare(strict_types=1);

namespace Noerd\Exceptions;

use RuntimeException;

/**
 * Always thrown: a static resource call without a person would pass every permission.
 */
final class MissingResourceContextException extends RuntimeException
{
    public static function forCall(string $resource): self
    {
        return new self("{$resource} was called statically without a person: there is no signed-in noerd user and no ResourceContext. Code without a person calls the domain service of the record.");
    }
}
