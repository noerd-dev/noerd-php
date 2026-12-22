<?php

declare(strict_types=1);

namespace Noerd\Tests;

use Illuminate\Support\Facades\DB;
use Noerd\Testing\TestCase as NoerdTestCase;

/**
 * The base of the package's own suite.
 */
abstract class TestCase extends NoerdTestCase
{
    /** The headers of an Inertia visit inside a modal. */
    public const array FRAME_VISIT = ['X-Inertia' => 'true', 'X-Noerd-Frame' => 'modal', 'X-Requested-With' => 'XMLHttpRequest'];

    /** The headers of a write inside a modal. */
    public const array FRAME_WRITE = ['X-Noerd-Frame' => 'modal', 'Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'];

    /**
     * MySQL commits on every CREATE TABLE, so a test that expects a rollback opens its transaction again.
     */
    protected function reopenTransaction(): void
    {
        $pdo = DB::connection()->getPdo();

        if (! $pdo->inTransaction()) {
            $pdo->beginTransaction();
        }
    }
}
