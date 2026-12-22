<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use LogicException;
use ReflectionClass;

/**
 * The YAML a class names by convention, found in the one app folder of its package that holds it.
 *
 * @internal
 */
final class PackageYaml
{
    /** @var array<string, string> */
    private static array $components = [];

    /**
     * @param  class-string  $class
     *
     * @throws LogicException
     */
    public static function component(string $class, string $folder, string $name): ?string
    {
        $cacheKey = "{$class}|{$folder}|{$name}";

        if (isset(self::$components[$cacheKey])) {
            return self::$components[$cacheKey];
        }

        $root = self::packageRoot($class);
        $configs = $root === base_path() ? AppConfigsPath::absolute() : "{$root}/app-configs";
        $files = $root === null ? [] : (glob("{$configs}/*/{$folder}/{$name}.yml") ?: []);

        if ($root === base_path()) {
            $files = array_values(array_filter($files, fn(string $file): bool => (glob(ModulesPath::absolute('*/app-configs/' . basename(dirname($file, 2)) . "/{$folder}/{$name}.yml")) ?: []) === []));
        }

        if (count($files) > 1) {
            throw new LogicException(sprintf(
                '%s has several YAMLs: keep app-configs/{app}/%s/%s.yml in one app folder of %s.',
                $class,
                $folder,
                $name,
                $root,
            ));
        }

        $app = $files === [] ? null : basename(dirname($files[0], 2));

        if ($app === 'setup' && $root === self::packageRoot(self::class)) {
            $app = 'noerd';
        }

        if ($app === null) {
            return null;
        }

        return self::$components[$cacheKey] = "{$app}::{$name}";
    }

    /**
     * @param  class-string  $class
     */
    public static function packageRoot(string $class): ?string
    {
        $file = (new ReflectionClass($class))->getFileName();

        if ($file !== false && str_starts_with($file, base_path('app') . DIRECTORY_SEPARATOR)) {
            return base_path();
        }

        $directory = $file === false ? null : dirname($file);

        while ($directory !== null && ! is_file($directory . '/composer.json')) {
            $parent = dirname($directory);
            $directory = $parent === $directory ? null : $parent;
        }

        return $directory;
    }
}
