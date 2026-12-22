<?php

declare(strict_types=1);

namespace Noerd\Tests\Support\StringKeys\Resources;

use Illuminate\Database\Eloquent\Model;
use Noerd\Helpers\TenantHelper;
use Noerd\Resources\Resource;
use Noerd\Tests\Support\StringKeys\ZzUlidNote;

class ZzUlidNoteResource extends Resource
{
    protected string|false|null $listYaml = 'zzulid::zz-ulid-notes-list';

    protected string|false|null $detailYaml = 'zzulid::zz-ulid-note-detail';

    public static function model(): string
    {
        return ZzUlidNote::class;
    }

    public function performCreate(array $data): Model
    {
        return ZzUlidNote::query()->forceCreate([...$data, 'tenant_id' => TenantHelper::requireTenantId()]);
    }

    public function performUpdate(Model $record, array $data): Model
    {
        $record->fill($data)->save();

        return $record;
    }
}
