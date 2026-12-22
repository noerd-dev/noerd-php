<?php

declare(strict_types=1);

namespace Noerd\Contracts;

use Illuminate\Support\Collection;
use Noerd\Data\SetupCollectionDefinitionData;

/**
 * Where the setup collection definitions come from; a null tenant id means the current tenant.
 */
interface SetupCollectionDefinitionRepositoryContract
{
    /**
     * @return Collection<int, SetupCollectionDefinitionData>
     */
    public function all(?int $tenantId = null): Collection;

    /**
     * Find a definition by its filename (e.g. "expense_categories").
     */
    public function find(string $filename, ?int $tenantId = null): ?SetupCollectionDefinitionData;

    public function exists(string $filename, ?int $tenantId = null): bool;

    /**
     * @return array{title?: string, listTitle?: string, key?: string, description?: string, fields?: array<int, array<string, mixed>>}|null
     */
    public function resolveFields(string $filename): ?array;
}
