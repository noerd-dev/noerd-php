<?php

declare(strict_types=1);

namespace Noerd\Tests;

use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Noerd\Testing\TestCase as NoerdTestCase;

use function Orchestra\Testbench\load_migration_paths;

/**
 * The base of the package's own suite.
 */
abstract class TestCase extends NoerdTestCase
{
    /** The headers of an Inertia visit inside a modal. */
    public const array FRAME_VISIT = ['X-Inertia' => 'true', 'X-Noerd-Frame' => 'modal', 'X-Requested-With' => 'XMLHttpRequest'];

    /** The headers of a write inside a modal. */
    public const array FRAME_WRITE = ['X-Noerd-Frame' => 'modal', 'Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'];

    private static bool $testTablesMigrated = false;

    /**
     * Another suite of the same process may have migrated already, without the tables of this one.
     */
    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        if (! static::usesRefreshDatabaseTestingConcern()) {
            return;
        }

        load_migration_paths($this->app, __DIR__ . '/database/migrations');

        if (! self::$testTablesMigrated) {
            RefreshDatabaseState::$migrated = false;
            self::$testTablesMigrated = true;
        }
    }
}
