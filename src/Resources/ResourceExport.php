<?php

declare(strict_types=1);

namespace Noerd\Resources;

use Closure;

/**
 * Every record a list call selects, with rows read lazily in chunks.
 */
final readonly class ResourceExport
{
    /**
     * @param  list<array{field: string, label?: string, type?: string}>  $columns
     * @param  Closure(): iterable<int, array<string, mixed>>  $rows
     */
    public function __construct(
        public array $columns,
        private Closure $rows,
    ) {}

    /**
     * @return iterable<int, array<string, mixed>>
     */
    public function rows(): iterable
    {
        return ($this->rows)();
    }
}
