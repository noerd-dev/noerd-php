<?php

declare(strict_types=1);

namespace Noerd\Resources\Definition;

use InvalidArgumentException;

/** @internal */
final class InvalidScreenConfigException extends InvalidArgumentException
{
    public static function at(string $file, string $key, string $reason): self
    {
        return new self(sprintf('%s: [%s] %s', $file, $key, $reason));
    }
}
