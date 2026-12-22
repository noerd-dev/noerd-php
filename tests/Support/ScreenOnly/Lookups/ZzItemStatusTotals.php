<?php

declare(strict_types=1);

namespace Noerd\Tests\Support\ScreenOnly\Lookups;

use Illuminate\Database\Eloquent\Builder;
use Noerd\Resources\ListLookup;
use Noerd\Tests\Support\ScreenOnly\Resources\ZzScreenItemResource;

final class ZzItemStatusTotals extends ListLookup
{
    protected string $resource = ZzScreenItemResource::class;

    public function description(): string
    {
        return 'The number of the listed items, under their title column.';
    }

    public function handle(Builder $rows): array
    {
        return ['title' => (string) $rows->count()];
    }
}
