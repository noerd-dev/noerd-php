<?php

declare(strict_types=1);

namespace Noerd\Tests\Support\ScreenOnly\Lookups;

use Noerd\Helpers\TenantHelper;
use Noerd\Resources\Lookup;
use Noerd\Tests\Support\ScreenOnly\Resources\ZzScreenItemResource;
use Noerd\Tests\Support\ScreenOnly\ZzScreenItem;

final class ZzOpenItemCount extends Lookup
{
    protected string $resource = ZzScreenItemResource::class;

    public function description(): string
    {
        return 'Counts the open items.';
    }

    public function handle(): int
    {
        return ZzScreenItem::query()->where('tenant_id', TenantHelper::requireTenantId())->where(fn($query) => $query->whereNull('status')->orWhere('status', '!=', 'done'))->count();
    }
}
