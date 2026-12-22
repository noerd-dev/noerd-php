<?php

declare(strict_types=1);

namespace Noerd\Tests\Support\ScreenOnly\Actions;

use Noerd\Resources\Action;
use Noerd\Tests\Support\ScreenOnly\Resources\ZzScreenItemResource;
use Noerd\Tests\Support\ScreenOnly\ZzScreenItem;

final class ResetZzItems extends Action
{
    protected string $resource = ZzScreenItemResource::class;

    protected bool|string $confirm = 'Clear the status of every item?';

    protected bool $destructive = true;

    public function description(): string
    {
        return 'Clears the status of every item; runs on no record and takes no input.';
    }

    public function handle(): void
    {
        ZzScreenItem::query()->update(['status' => null]);
        $this->answer('Reset.');
    }
}
