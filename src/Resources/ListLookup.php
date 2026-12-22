<?php

declare(strict_types=1);

namespace Noerd\Resources;

/**
 * A lookup over the rows a list would show, such as the totals of a summary row: `handle(Builder $rows)`.
 */
abstract class ListLookup extends Lookup
{
    final public function inputs(): array
    {
        return [
            Field::fromArray('filters', ['type' => 'map', 'nullable' => true, 'description' => 'The list filters, by field.']),
            Field::fromArray('search', ['type' => 'string', 'nullable' => true, 'description' => 'The search of the list.']),
        ];
    }
}
