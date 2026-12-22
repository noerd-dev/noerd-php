<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use RuntimeException;

/**
 * Where the generators find their stubs; the project's `stubs/noerd` first, then the core's.
 *
 * @internal
 */
final class StubPaths
{
    /**
     * @throws RuntimeException
     */
    public static function resolve(string $stub): string
    {
        foreach ([base_path('stubs/noerd'), self::coreDirectory()] as $directory) {
            if (is_file($directory . '/' . $stub)) {
                return $directory . '/' . $stub;
            }
        }

        throw new RuntimeException("Stub not found: {$stub}.");
    }

    public static function coreDirectory(): string
    {
        return dirname(__DIR__) . '/Commands/stubs';
    }
}
