<?php

declare(strict_types=1);

namespace Noerd\Testing;

use Composer\Autoload\ClassLoader;
use Illuminate\Filesystem\Filesystem;
use Noerd\Helpers\AppConfigsPath;
use Noerd\Uploads\TemporaryUpload;
use ReflectionClass;

/**
 * Loads the test helpers, which stay out of the production autoload.
 */
final class HelperLoader
{
    private static bool $isolated = false;

    /**
     * Safe to call repeatedly.
     */
    public static function load(): void
    {
        require_once __DIR__ . '/helpers.php';

        self::isolateFiles();
    }

    /**
     * Every test process reads a fresh copy of the shipped configs and keeps its uploads in a folder of its own.
     */
    private static function isolateFiles(): void
    {
        if (self::$isolated) {
            return;
        }

        self::$isolated = true;
        $copy = sys_get_temp_dir() . '/noerd-app-configs-' . getmypid();
        $uploads = sys_get_temp_dir() . '/noerd-tmp-' . getmypid();

        AppConfigsPath::useForTesting(dirname((string) (new ReflectionClass(ClassLoader::class))->getFileName(), 3), $copy);
        TemporaryUpload::useDirectoryForTesting($uploads);

        register_shutdown_function(static function () use ($copy, $uploads): void {
            foreach ([$copy, $uploads] as $directory) {
                if (is_dir($directory)) {
                    (new Filesystem())->deleteDirectory($directory);
                }
            }
        });
    }
}
