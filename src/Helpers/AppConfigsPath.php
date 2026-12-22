<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Illuminate\Support\Facades\File;
use Noerd\Providers\NoerdModuleServiceProvider;
use ReflectionClass;

/**
 * The project's copy of the app configs; every path into it is built here.
 */
final class AppConfigsPath
{
    /**
     * The project root whose copy the tests must never read, and the throwaway copy they read instead.
     *
     * @var array{project: string, copy: string, seeded: bool}|null
     */
    private static ?array $testing = null;

    public static function absolute(string $path = ''): string
    {
        $path = mb_ltrim($path, '/');

        return self::root() . ($path !== '' ? '/' . $path : '');
    }

    /**
     * The folder of the setup collection YAMLs (`noerd.collections.setup_yaml_path`, relative to the project).
     */
    public static function setupCollections(): string
    {
        $configured = mb_trim((string) config('noerd.collections.setup_yaml_path', 'app-configs/setup/collections'), '/');

        return str_starts_with($configured . '/', 'app-configs/')
            ? self::absolute(mb_substr($configured, mb_strlen('app-configs')))
            : base_path($configured);
    }

    /**
     * Read and write a fresh copy of the shipped configs instead of the project's whenever the base path is that project.
     */
    public static function useForTesting(string $projectRoot, string $copy): void
    {
        self::$testing = ['project' => realpath($projectRoot) ?: $projectRoot, 'copy' => $copy, 'seeded' => false];
    }

    /**
     * The app configs the core and every loaded module ship, also from `vendor/`.
     *
     * @return list<string>
     */
    public static function shipped(): array
    {
        $sources = [dirname(__DIR__, 2) . '/app-configs'];

        foreach (app()->getProviders(NoerdModuleServiceProvider::class) as $provider) {
            $sources[] = dirname((string) (new ReflectionClass($provider))->getFileName(), 3) . '/app-configs';
        }

        return array_values(array_unique(array_filter($sources, is_dir(...))));
    }

    private static function isTesting(): bool
    {
        return self::$testing !== null && self::$testing['project'] === (realpath(base_path()) ?: base_path());
    }

    private static function root(): string
    {
        if (! self::isTesting()) {
            return base_path('app-configs');
        }

        if (! self::$testing['seeded']) {
            self::$testing['seeded'] = true;
            self::seed(self::$testing['copy']);
        }

        return self::$testing['copy'];
    }

    /**
     * What a fresh installation holds: the configs the core and every loaded module ship, and the project's own apps.
     */
    private static function seed(string $copy): void
    {
        File::deleteDirectory($copy);
        File::ensureDirectoryExists($copy);

        foreach (self::shipped() as $source) {
            File::copyDirectory($source, $copy);
        }

        foreach (is_dir(base_path('app-configs')) ? File::directories(base_path('app-configs')) : [] as $folder) {
            if (! is_dir($copy . '/' . basename($folder))) {
                File::copyDirectory($folder, $copy . '/' . basename($folder));
            }
        }
    }
}
