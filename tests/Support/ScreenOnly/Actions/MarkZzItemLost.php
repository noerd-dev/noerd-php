<?php

declare(strict_types=1);

namespace Noerd\Tests\Support\ScreenOnly\Actions;

use Noerd\Resources\Action;
use Noerd\Tests\Support\ScreenOnly\Resources\ZzScreenItemResource;
use Noerd\Tests\Support\ScreenOnly\ZzScreenItem;

final class MarkZzItemLost extends Action
{
    protected string $resource = ZzScreenItemResource::class;

    protected bool $destructive = true;

    public function description(): string
    {
        return 'Is offered by no screen.';
    }

    public function handle(ZzScreenItem $item): void {}
}
