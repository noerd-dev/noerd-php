<?php

declare(strict_types=1);

namespace Noerd\Tests\Support\ScreenOnly\Dialogs;

use Illuminate\Database\Eloquent\Model;
use Noerd\Resources\Dialog;
use Noerd\Tests\Support\ScreenOnly\Resources\ZzScreenItemResource;
use Noerd\Tests\Support\ScreenOnly\ZzScreenItem;

final class ArchiveZzItem extends Dialog
{
    protected string $resource = ZzScreenItemResource::class;

    protected ?string $yaml = 'zzscreen::archive-zz-item-dialog';

    protected bool $bulk = true;

    protected ?string $requires = 'zz_archive';

    public function description(): string
    {
        return 'Archives the item; needs the named action zz_archive.';
    }

    public function unavailable(?Model $record): ?string
    {
        return $record?->getAttribute('title') === 'Locked' ? 'The item is locked.' : null;
    }

    public function handle(ZzScreenItem $item, ?string $reason = null): void
    {
        $item->forceFill(['status' => $reason ?? 'archived'])->save();
    }
}
