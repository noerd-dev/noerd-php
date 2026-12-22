<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Noerd\Helpers\PackageMigration;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    Schema::create('zz_rollback_things', fn(Blueprint $table) => $table->id());

    $this->migrationRepository = app('migrator')->getRepository();
    $this->rollBack = fn() => PackageMigration::dropTable('zz_rollback_things', '/package/database/migrations/0002_01_01_000099_create_zz_rollback_things_table.php');
});

it('drops the table with the only migration that created it', function (): void {
    $this->migrationRepository->log('0002_01_01_000099_create_zz_rollback_things_table', 99);

    ($this->rollBack)();

    expect(Schema::hasTable('zz_rollback_things'))->toBeFalse();
});

it('keeps the table while a copy of the migration with another date has run', function (): void {
    $this->migrationRepository->log('2026_12_21_101010_create_zz_rollback_things_table', 99);

    ($this->rollBack)();

    expect(Schema::hasTable('zz_rollback_things'))->toBeTrue();
});

it('keeps the accounts of the installation when one of two copies is rolled back', function (): void {
    $this->migrationRepository->log('2026_12_21_101010_create_noerd_users_table', 99);

    (require dirname(__DIR__, 2) . '/database/migrations/0002_01_01_000004_create_noerd_users_table.php')->down();

    expect(Schema::hasTable('noerd_users'))->toBeTrue();
});
