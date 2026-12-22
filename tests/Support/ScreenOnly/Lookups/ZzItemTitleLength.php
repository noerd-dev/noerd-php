<?php

declare(strict_types=1);

namespace Noerd\Tests\Support\ScreenOnly\Lookups;

use Noerd\Resources\Attributes\Input;
use Noerd\Resources\Lookup;
use Noerd\Tests\Support\ScreenOnly\Resources\ZzScreenItemResource;
use Noerd\Tests\Support\ScreenOnly\ZzScreenItem;

final class ZzItemTitleLength extends Lookup
{
    protected string $resource = ZzScreenItemResource::class;

    public function description(): string
    {
        return 'The length of the title, times a factor.';
    }

    public function handle(ZzScreenItem $item, #[Input(min: 1)] int $factor = 1): int
    {
        return mb_strlen((string) $item->title) * $factor;
    }
}
