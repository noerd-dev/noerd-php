<?php

declare(strict_types=1);

namespace Noerd\Helpers;

/**
 * A path on the own host: never a scheme, a protocol-relative "//host", a backslash a browser reads as one or a control character.
 */
final class RelativePath
{
    public static function isSafe(?string $path): bool
    {
        return is_string($path)
            && str_starts_with($path, '/')
            && ! str_starts_with($path, '//')
            && ! str_contains($path, '\\')
            && preg_match('/[\x00-\x1F\x7F]/', $path) !== 1;
    }
}
