<?php

declare(strict_types=1);

namespace Noerd\Tests\Support\StandaloneDialog\Dialogs;

use Noerd\Resources\Dialog;
use Noerd\Tests\Support\ScreenOnly\Resources\ZzScreenItemResource;

/**
 * A dialog of the item list that leads on to the dialog without a resource.
 */
final class HandOverZzItems extends Dialog
{
    protected string $resource = ZzScreenItemResource::class;

    protected ?string $yaml = 'zzscreen::hand-over-zz-items-dialog';

    public function description(): string
    {
        return 'Hands over to the welcome.';
    }

    public function handle(string $name): void
    {
        $this->answer('Handed over.');
        $this->then(WelcomeZzGuest::class, arguments: ['name' => $name]);
    }
}
