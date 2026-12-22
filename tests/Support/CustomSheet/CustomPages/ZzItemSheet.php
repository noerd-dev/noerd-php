<?php

declare(strict_types=1);

namespace Noerd\Tests\Support\CustomSheet\CustomPages;

use Illuminate\Database\Eloquent\Model;
use Noerd\CustomPages\Attributes\Tool;
use Noerd\CustomPages\CustomPage;
use Noerd\Resources\Attributes\Input;
use Noerd\Resources\Download;
use Noerd\Tests\Support\ScreenOnly\Resources\ZzScreenItemResource;
use Noerd\Tests\Support\ScreenOnly\ZzScreenItem;
use Noerd\Uploads\TemporaryUpload;

final class ZzItemSheet extends CustomPage
{
    protected ?string $resource = ZzScreenItemResource::class;

    protected ?string $yaml = 'zzscreen::zz-item-sheet';

    public function props(?Model $record, array $query = []): array
    {
        return ['heading' => mb_strtoupper((string) $record->title)];
    }

    #[Tool('The title in capitals.', readOnly: true)]
    public function shout(ZzScreenItem $record, #[Input('Repeat the title this often.', min: 1, max: 3)] int $times = 1): string
    {
        return mb_trim(str_repeat(mb_strtoupper((string) $record->title) . ' ', $times));
    }

    #[Tool('Renames the item.', confirm: 'Rename the item?', message: 'Item renamed.')]
    public function rename(ZzScreenItem $record, #[Input('The new title.', max: 20)] string $title): array
    {
        $record->forceFill(['title' => $title])->save();

        return ['title' => $title];
    }

    #[Tool('Copies the item and goes on to the copy.')]
    public function copy(ZzScreenItem $record): int
    {
        $copy = ZzScreenItem::query()->create(['title' => $record->title . ' copy']);
        $this->answer(__('Item copied.'), route('zz.item-sheet', ['modelId' => $copy->id], false));

        return (int) $copy->id;
    }

    #[Tool('Prints the item.', readOnly: true, channels: ['screen'])]
    public function print(ZzScreenItem $record): array
    {
        return [];
    }

    #[Tool('The item as a file.', readOnly: true)]
    public function export(ZzScreenItem $record): Download
    {
        return Download::of($record->title . '.csv', "title\n{$record->title}\n");
    }

    #[Tool('Takes the title from a file and answers a receipt.')]
    public function import(ZzScreenItem $record, #[Input('The title.', accept: ['txt'], maxSize: 5)] TemporaryUpload $file): Download
    {
        $record->forceFill(['title' => $file->getContent()])->save();

        return Download::of('receipt.txt', 'Read ' . $file->getClientOriginalName());
    }

    public function helper(): string
    {
        return 'not a tool';
    }
}
