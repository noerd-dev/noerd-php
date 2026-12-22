<?php

declare(strict_types=1);

namespace Noerd\Tests\Support\StandaloneDialogBroken\Dialogs;

use Noerd\Resources\Dialog;
use Noerd\Tests\Support\ScreenOnly\ZzScreenItem;

/**
 * Names no $resource but asks for a record.
 */
final class BrokenZzDialog extends Dialog
{
    protected ?string $yaml = 'zzscreen::broken-zz-dialog';

    public function description(): string
    {
        return 'Broken.';
    }

    public function handle(ZzScreenItem $item): void {}
}
