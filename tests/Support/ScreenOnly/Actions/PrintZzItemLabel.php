<?php

declare(strict_types=1);

namespace Noerd\Tests\Support\ScreenOnly\Actions;

use Noerd\Resources\Action;
use Noerd\Tests\Support\ScreenOnly\Resources\ZzScreenItemResource;
use Noerd\Tests\Support\ScreenOnly\ZzScreenItem;

final class PrintZzItemLabel extends Action
{
    protected string $resource = ZzScreenItemResource::class;

    protected ?array $channels = ['screen'];

    public function description(): string
    {
        return 'Prints the label on the printer next to the person.';
    }

    public function handle(ZzScreenItem $item): void
    {
        $this->answer('Printed.', $item);
    }
}
