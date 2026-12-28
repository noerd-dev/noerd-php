<?php

declare(strict_types=1);

namespace Noerd\Testing;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\File;
use Inertia\ServiceProvider as InertiaServiceProvider;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Models\NoerdUser;
use Noerd\Providers\NoerdServiceProvider;

use function Orchestra\Testbench\default_migration_path;
use function Orchestra\Testbench\load_migration_paths;

use Orchestra\Testbench\TestCase as BaseTestCase;
use PDO;
use Throwable;

// The test helpers are not in the production autoload; other TestCases load them in their tests/Pest.php.
HelperLoader::load();

/**
 * The standalone Testbench test case of noerd; a module suite using it requires orchestra/testbench itself.
 */
abstract class TestCase extends BaseTestCase
{
    /**
     * RefreshDatabaseState is shared with a host suite in one process, so each suite gets its own view of it.
     */
    private static bool $testbenchMigrated = false;

    /** @var array<string, PDO> */
    private static array $testbenchInMemoryConnections = [];

    private static bool $hostMigrated = false;

    /** @var array<string, PDO> */
    private static array $hostInMemoryConnections = [];

    private static bool $refreshDatabaseStateSwapped = false;

    private static ?string $skeleton = null;

    protected function setUp(): void
    {
        self::flushGuardableColumnsCache();
        $this->swapInTestbenchRefreshDatabaseState();

        try {
            parent::setUp();
        } catch (Throwable $exception) {
            $this->swapOutTestbenchRefreshDatabaseState();

            throw $exception;
        }

        $this->linkModuleIntoSkeleton(self::packageRoot(), 'noerd');
        $this->publishPackageIntoSkeleton();
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            $this->swapOutTestbenchRefreshDatabaseState();
            self::flushGuardableColumnsCache();
        }
    }

    /**
     * Every test process gets a skeleton of its own, so suites run in parallel without sharing a file.
     */
    public static function applicationBasePath(): string
    {
        if (self::$skeleton === null) {
            $filesystem = new Filesystem();
            $skeleton = sys_get_temp_dir() . '/noerd-skeleton-' . getmypid();

            $filesystem->deleteDirectory($skeleton);
            $filesystem->makeDirectory($skeleton);

            // These two hold links into the checkout, which a copy would follow.
            foreach (array_diff((array) scandir(parent::applicationBasePath()), ['.', '..', 'app-modules', 'vendor']) as $entry) {
                $path = parent::applicationBasePath() . '/' . $entry;
                is_dir($path) ? $filesystem->copyDirectory($path, "{$skeleton}/{$entry}") : $filesystem->copy($path, "{$skeleton}/{$entry}");
            }

            register_shutdown_function(static fn(): bool => $filesystem->deleteDirectory($skeleton));

            self::$skeleton = $skeleton;
        }

        return self::$skeleton;
    }

    protected static function packageRoot(): string
    {
        return dirname(__DIR__, 2);
    }

    protected function getPackageProviders($app): array
    {
        return [InertiaServiceProvider::class, NoerdServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('a', 32)));
        $app['config']->set('auth.providers.users.model', NoerdUser::class);

        $app['config']->set('noerd.tenants.enabled', true);
        $app['config']->set('noerd.generators.search_modules', true);

        // Switches a server may set by its environment: a test that needs another answer sets it itself.
        $app['config']->set('noerd.features.password_login', true);
        $app['config']->set('noerd.features.username_login', false);
        $app['config']->set('noerd.appearance.theme', 'default');

        // Guard-less actingAs() calls resolve the default guard.
        $app['config']->set('auth.defaults.guard', 'noerd');
        $app['config']->set('auth.defaults.passwords', 'noerd_users');

        // The pages ship with @noerd/react, which a PHP suite does not install.
        $app['config']->set('inertia.testing.ensure_pages_exist', false);
        $app['config']->set('session.driver', 'array');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('mail.default', 'array');
        $app['config']->set('hashing.bcrypt.rounds', 4);
        $app['config']->set('auth.timebox_duration', 0);

        // Assertions run on English source strings, whatever the host's APP_LOCALE.
        $app['config']->set('app.locale', 'en');
        $app['config']->set('app.fallback_locale', 'en');

        // A dedicated variable (not DB_CONNECTION), so a host's CI environment never leaks in.
        $app['config']->set('database.default', Env::get('NOERD_TESTBENCH_DB', 'testing'));
        $app['config']->set('database.connections.testing.foreign_key_constraints', true);
    }

    protected function defineDatabaseMigrations(): void
    {
        // Not loadMigrationsFrom(): it migrates eagerly and rolls back after each test, a rebuild per test on a real database.
        if (static::usesRefreshDatabaseTestingConcern()) {
            load_migration_paths($this->app, default_migration_path());
        }
    }

    /**
     * Link a module into the skeleton's app-modules/ so its YAML is discovered; no-op inside the host.
     */
    protected function linkModuleIntoSkeleton(string $moduleRoot, ?string $name = null): void
    {
        $target = base_path('app-modules/' . ($name ?? basename($moduleRoot)));

        // A link left by a moved or deleted checkout may dangle or point at a foreign tree.
        if (is_link($target) && realpath($target) !== realpath($moduleRoot)) {
            @unlink($target);
        }

        if (file_exists($target) || is_link($target)) {
            return;
        }

        File::ensureDirectoryExists(base_path('app-modules'));
        @symlink($moduleRoot, $target);

        StaticConfigHelper::clearModuleSourceCache();
        StaticConfigHelper::flushRuntimeCaches();
    }

    /**
     * Eloquent memoizes guardable columns per process; testbench and host schemas differ, so flush around every test.
     */
    private static function flushGuardableColumnsCache(): void
    {
        Closure::bind(static function (): void {
            Model::$guardableColumns = [];
        }, null, Model::class)();
    }

    private function swapInTestbenchRefreshDatabaseState(): void
    {
        self::$hostMigrated = RefreshDatabaseState::$migrated;
        self::$hostInMemoryConnections = RefreshDatabaseState::$inMemoryConnections;

        RefreshDatabaseState::$migrated = self::$testbenchMigrated;
        RefreshDatabaseState::$inMemoryConnections = self::$testbenchInMemoryConnections;

        self::$refreshDatabaseStateSwapped = true;
    }

    private function swapOutTestbenchRefreshDatabaseState(): void
    {
        if (! self::$refreshDatabaseStateSwapped) {
            return;
        }

        self::$testbenchMigrated = RefreshDatabaseState::$migrated;
        self::$testbenchInMemoryConnections = RefreshDatabaseState::$inMemoryConnections;

        RefreshDatabaseState::$migrated = self::$hostMigrated;
        RefreshDatabaseState::$inMemoryConnections = self::$hostInMemoryConnections;

        self::$refreshDatabaseStateSwapped = false;
    }

    /**
     * Publish the app configs and config/noerd.php into the skeleton like noerd:install; no-op inside the host.
     */
    private function publishPackageIntoSkeleton(): void
    {
        // Compared by content, not mtime: tests that back up and restore a file rewrite it.
        $configSource = self::packageRoot() . '/app-configs';
        $configTarget = base_path('app-configs');

        if (! $this->publishedConfigsMatch($configSource, $configTarget)) {
            foreach (File::allFiles($configSource) as $file) {
                File::ensureDirectoryExists(dirname($configTarget . '/' . $file->getRelativePathname()));
                File::copy($file->getPathname(), $configTarget . '/' . $file->getRelativePathname());
            }
        }

        $configSource = self::packageRoot() . '/config/noerd.php';
        $configTarget = base_path('config/noerd.php');

        if (! file_exists($configTarget) || filemtime($configSource) > filemtime($configTarget)) {
            File::copy($configSource, $configTarget);
        }
    }

    /**
     * Extra files in the skeleton (test fixtures) are ignored.
     */
    private function publishedConfigsMatch(string $source, string $target): bool
    {
        foreach (File::allFiles($source) as $file) {
            $copy = $target . '/' . $file->getRelativePathname();

            if (! file_exists($copy) || file_get_contents($copy) !== $file->getContents()) {
                return false;
            }
        }

        return true;
    }
}
