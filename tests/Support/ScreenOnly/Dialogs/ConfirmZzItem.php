<?php

declare(strict_types=1);

namespace Noerd\Tests\Support\ScreenOnly\Dialogs;

use Noerd\Resources\Dialog;
use Noerd\Tests\Support\ScreenOnly\Resources\ZzScreenItemResource;
use Noerd\Tests\Support\ScreenOnly\ZzScreenItem;

/**
 * The middle of a chain: leads on to `import_zz_items`, a dialog without a record.
 */
final class ConfirmZzItem extends Dialog
{
    protected string $resource = ZzScreenItemResource::class;

    protected ?string $yaml = 'zzscreen::confirm-zz-item-dialog';

    public function description(): string
    {
        return 'Notes the item and leads on to the import.';
    }

    public function handle(ZzScreenItem $item, string $note): void
    {
        $item->forceFill(['status' => $note])->save();
        $this->answer('Noted.');
        $this->then(ImportZzItems::class, arguments: ['title' => 'From the chain']);
    }
}
