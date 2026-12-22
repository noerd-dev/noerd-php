<?php

declare(strict_types=1);

namespace Noerd\Tests\Support\GatewaySteps\Dialogs;

use Noerd\Resources\Dialog;
use Noerd\Tests\Support\GatewaySteps\ZzGatewayNote;
use Noerd\Tests\Support\GatewaySteps\ZzGatewayNoteResource;

final class CloseZzNote extends Dialog
{
    protected string $resource = ZzGatewayNoteResource::class;

    protected ?string $yaml = 'zzgateway::close-zz-note-dialog';

    public function description(): string
    {
        return 'Close the note.';
    }

    public function handle(ZzGatewayNote $note, string $reason): void
    {
        $note->update(['status' => 'done', 'custom_attributes' => ['reason' => $reason]]);
    }
}
