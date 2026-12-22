<?php

declare(strict_types=1);

namespace Noerd\Tests\Support\ScreenOnly\Dialogs;

use Illuminate\Database\Eloquent\Model;
use Noerd\Resources\Dialog;
use Noerd\Tests\Support\ScreenOnly\Resources\ZzScreenItemResource;
use Noerd\Tests\Support\ScreenOnly\ZzScreenItem;

/**
 * The start of a chain: leads on to `confirm_zz_item` or, with `way: archive`, to `archive_zz_item`.
 */
final class GreetZzItem extends Dialog
{
    /** Why it cannot run now — null while it can. */
    public static ?string $unavailable = null;

    protected string $resource = ZzScreenItemResource::class;

    protected ?string $yaml = 'zzscreen::greet-zz-item-dialog';

    protected bool $bulk = true;

    public function description(): string
    {
        return 'Greets the item and leads on to the next dialog.';
    }

    public function unavailable(?Model $record): ?string
    {
        return self::$unavailable;
    }

    public function handle(ZzScreenItem $item, string $name, ?string $way = null): void
    {
        $this->answer("Hello {$name}.", lines: [['label' => 'Code', 'value' => 'zz-42', 'secret' => true]]);
        $this->then($way === 'archive' ? ArchiveZzItem::class : ConfirmZzItem::class, $item);
    }
}
