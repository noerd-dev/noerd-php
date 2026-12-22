<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Yaml\Yaml;

/**
 * The parsed app configs of the installation, written by `noerd:cache` and read instead of the YAML files.
 *
 * @internal
 */
final class YamlCache
{
    /** @var array{files: array<string, array<mixed>>, modules: array<string, list<string>>}|false|null */
    private static array|false|null $loaded = null;

    private static bool $writtenInProcess = false;

    public static function path(): string
    {
        return app()->bootstrapPath('cache/noerd-yaml.php');
    }

    /**
     * Parse every YAML of the project's app configs and of the modules into the cache file.
     */
    public static function write(): int
    {
        self::clear();

        $files = [];
        $modules = [];

        foreach (self::files(AppConfigsPath::absolute()) as $file) {
            $files[self::key($file)] = self::parse($file);
        }

        foreach (glob(ModulesPath::absolute('*/app-configs'), GLOB_ONLYDIR) ?: [] as $directory) {
            $module = basename(dirname($directory));

            foreach (glob($directory . '/*', GLOB_ONLYDIR) ?: [] as $app) {
                $modules[basename($app)][] = $module;
            }

            foreach (self::files($directory) as $file) {
                $files[self::key($file)] = self::parse($file);
            }
        }

        file_put_contents(self::path(), '<?php return ' . var_export(['files' => $files, 'modules' => $modules], true) . ';' . PHP_EOL);
        self::$writtenInProcess = true;
        self::forget();

        return count($files);
    }

    public static function clear(): void
    {
        if (is_file($path = self::path())) {
            unlink($path);
        }

        self::$writtenInProcess = false;
        self::forget();
    }

    public static function forget(): void
    {
        self::$loaded = null;
    }

    public static function active(): bool
    {
        return self::loaded() !== false;
    }

    /**
     * The parsed file, or null when the cache does not hold it.
     *
     * @return array<mixed>|null
     */
    public static function get(string $path): ?array
    {
        $loaded = self::loaded();

        return $loaded === false ? null : ($loaded['files'][self::key($path)] ?? null);
    }

    /**
     * Whether the file exists, null without a cache.
     */
    public static function exists(string $path): ?bool
    {
        $loaded = self::loaded();

        return $loaded === false ? null : isset($loaded['files'][self::key($path)]);
    }

    /**
     * The cached files of a folder whose name starts with the prefix, null without a cache.
     *
     * @return list<string>|null
     */
    public static function filesStartingWith(string $directory, string $prefix): ?array
    {
        $loaded = self::loaded();

        if ($loaded === false) {
            return null;
        }

        $directory = self::key($directory) . '/';
        $found = [];

        foreach (array_keys($loaded['files']) as $file) {
            if (str_starts_with($file, $directory . $prefix) && ! str_contains(mb_substr($file, mb_strlen($directory)), '/')) {
                $found[] = str_starts_with($file, '/') || str_contains($file, ':') ? $file : self::normalized(base_path($file));
            }
        }

        sort($found);

        return $found;
    }

    /**
     * The modules shipping a folder per app, null without a cache.
     *
     * @return array<string, list<string>>|null
     */
    public static function modules(): ?array
    {
        $loaded = self::loaded();

        return $loaded === false ? null : $loaded['modules'];
    }

    /**
     * @return array{files: array<string, array<mixed>>, modules: array<string, list<string>>}|false
     */
    private static function loaded(): array|false
    {
        if (self::$loaded !== null) {
            return self::$loaded;
        }

        // A cache left by `optimize` in a project never reaches its tests.
        if (! is_file($path = self::path()) || (app()->runningUnitTests() && ! self::$writtenInProcess)) {
            return self::$loaded = false;
        }

        $cache = require $path;

        return self::$loaded = is_array($cache) ? $cache : false;
    }

    /**
     * Relative to the project, so a cache built in one folder is read in another (an image, a release folder).
     */
    private static function key(string $path): string
    {
        $path = self::normalized($path);
        $root = self::normalized(base_path()) . '/';

        return str_starts_with($path, $root) ? mb_substr($path, mb_strlen($root)) : $path;
    }

    private static function normalized(string $path): string
    {
        return (string) preg_replace('#/+#', '/', str_replace(DIRECTORY_SEPARATOR, '/', $path));
    }

    /**
     * @return array<mixed>
     */
    private static function parse(string $file): array
    {
        $parsed = Yaml::parse((string) file_get_contents($file));

        return is_array($parsed) ? $parsed : [];
    }

    /**
     * @return list<string>
     */
    private static function files(string $directory): array
    {
        if (! is_dir($directory)) {
            return [];
        }

        $files = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'yml') {
                $files[] = self::normalized($file->getPathname());
            }
        }

        sort($files);

        return $files;
    }
}
