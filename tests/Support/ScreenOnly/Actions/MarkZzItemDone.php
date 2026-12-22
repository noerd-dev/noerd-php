<?php

declare(strict_types=1);

namespace Noerd\Tests\Support\ScreenOnly\Actions;

use Noerd\Resources\Action;
use Noerd\Tests\Support\ScreenOnly\Resources\ZzScreenItemResource;
use Noerd\Tests\Support\ScreenOnly\ZzScreenItem;

final class MarkZzItemDone extends Action
{
    protected string $resource = ZzScreenItemResource::class;

    protected bool $bulk = true;

    public function description(): string
    {
        return 'Marks the item as done.';
    }

    public function handle(ZzScreenItem $item): void
    {
        $item->forceFill(['status' => 'done'])->save();
        $this->answer(':count marked done.', counts: ['count' => 1]);
    }
}
