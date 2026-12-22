<?php

declare(strict_types=1);

namespace Noerd\Tests\Support\StringKeys\Dialogs;

use Noerd\Resources\Dialog;
use Noerd\Tests\Support\StringKeys\Resources\ZzUlidNoteResource;
use Noerd\Tests\Support\StringKeys\ZzUlidNote;

final class RetitleZzUlidNote extends Dialog
{
    protected string $resource = ZzUlidNoteResource::class;

    protected ?string $yaml = 'zzulid::retitle-zz-ulid-note-dialog';

    protected bool $bulk = true;

    public function description(): string
    {
        return 'Gives the note another title.';
    }

    public function handle(ZzUlidNote $note, string $title): void
    {
        $note->forceFill(['title' => $title])->save();
    }
}
