<?php

declare(strict_types=1);

namespace Noerd\Tests\Support\GatewaySteps;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Noerd\Resources\Resource;

class ZzGatewayNoteResource extends Resource
{
    /** @var (Closure(array<string, mixed>): array<string, mixed>)|null */
    public static ?Closure $startValues = null;

    protected string|false|null $listYaml = 'zzgateway::zz-gateway-notes-list';

    protected string|false|null $detailYaml = 'zzgateway::zz-gateway-note-detail';

    public static function model(): string
    {
        return ZzGatewayNote::class;
    }

    public function defaults(array $given = []): array
    {
        return self::$startValues === null ? [] : (self::$startValues)($given);
    }

    public function reactions(): array
    {
        return [
            'status' => fn(array $values): array => $values['status'] === 'done' ? [...$values, 'email' => 'closed@example.test'] : $values,
            'parent_id' => fn(array $values, ?Model $record): array => ['email' => ($record?->getAttribute('title') ?? 'new') . '@example.test'],
        ];
    }

    public function performCreate(array $data): Model
    {
        $note = ZzGatewayNote::create($data);

        if ($note->title === 'Answered') {
            $this->answer('Zz noted.', $note, lines: [['label' => 'Code', 'value' => 'zz-1', 'secret' => true]]);
        }

        return $note;
    }

    public function performUpdate(Model $record, array $data): Model
    {
        if (array_key_exists('custom_attributes', $data)) {
            $data['custom_attributes'] = array_merge($record->custom_attributes ?? [], $data['custom_attributes'] ?? []);
        }

        $record->fill($data)->save();

        return $record;
    }

    public function performDelete(Model $record): void
    {
        $record->delete();

        if ($record->getAttribute('title') === 'Answered') {
            $this->answer('Zz gone.', $record);
        }
    }
}
