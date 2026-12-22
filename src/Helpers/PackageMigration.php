<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Schema;

/**
 * The rollback of a package migration whose up() leaves an existing table alone.
 *
 * @internal
 */
final class PackageMigration
{
    /**
     * Drop the table unless another copy of the same migration has run: that copy, or the package, still needs it.
     */
    public static function dropTable(string $table, string $migrationFile): void
    {
        $name = basename($migrationFile, '.php');
        $suffix = '_' . (string) preg_replace('/^\d{4}_\d{2}_\d{2}_\d{6}_/', '', $name);

        /** @var Migrator $migrator */
        $migrator = app('migrator');
        $repository = $migrator->getRepository();

        $copies = $repository->repositoryExists()
            ? array_filter($repository->getRan(), fn(string $ran): bool => $ran !== $name && str_ends_with($ran, $suffix))
            : [];

        if ($copies !== []) {
            return;
        }

        Schema::dropIfExists($table);
    }
}
