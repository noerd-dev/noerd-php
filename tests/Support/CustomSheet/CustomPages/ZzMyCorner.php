<?php

declare(strict_types=1);

namespace Noerd\Tests\Support\CustomSheet\CustomPages;

use Illuminate\Database\Eloquent\Model;
use Noerd\CustomPages\Attributes\Tool;
use Noerd\CustomPages\CustomPage;
use Noerd\Resources\Attributes\Input;

final class ZzMyCorner extends CustomPage
{
    protected ?string $yaml = 'zzscreen::zz-my-corner';

    public function props(?Model $record, array $query = []): array
    {
        return ['name' => (string) $this->user()?->name];
    }

    #[Tool('Renames the signed-in person.', message: 'Renamed.')]
    public function rename(#[Input('The new name.', max: 40)] string $name): array
    {
        $this->user()?->forceFill(['name' => $name])->save();

        return ['name' => $name];
    }

    #[Tool('Renames the signed-in person under a named action.', requires: 'zz_rename_self')]
    public function renameGranted(#[Input('The new name.', max: 40)] string $name): array
    {
        return $this->rename($name);
    }
}
