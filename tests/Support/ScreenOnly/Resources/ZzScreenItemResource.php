<?php

declare(strict_types=1);

namespace Noerd\Tests\Support\ScreenOnly\Resources;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Noerd\Helpers\TenantHelper;
use Noerd\Resources\Resource;
use Noerd\Tests\Support\ScreenOnly\ZzScreenItem;

class ZzScreenItemResource extends Resource
{
    /** @var (Closure(array<string, mixed>, array<string, mixed>): array<string, mixed>)|null */
    public static ?Closure $listLayoutHook = null;

    /** @var (Closure(array<string, mixed>, array<string, mixed>, ?string): array<string, mixed>)|null */
    public static ?Closure $detailLayoutHook = null;

    /** @var (Closure(array<string, mixed>, array<string, mixed>, ?string): array<string, mixed>)|null */
    public static ?Closure $screenLayoutHook = null;

    /** @var list<string> */
    public static array $operations = ['list', 'get', 'create', 'update'];

    /** @var array<string, mixed> */
    public static array $defaults = [];

    protected string|false|null $listYaml = 'zzscreen::zz-screen-items-list';

    protected string|false|null $detailYaml = 'zzscreen::zz-screen-item-detail';

    public static function model(): string
    {
        return ZzScreenItem::class;
    }

    public static function contract(): array
    {
        return [
            'operations' => self::$operations,
            'hints' => ['update' => 'An item keeps its parent.'],
        ];
    }

    public function listLayout(array $config, array $query): array
    {
        return self::$listLayoutHook === null ? $config : (self::$listLayoutHook)($config, $query);
    }

    public function detailLayout(array $layout, array $query, ?string $modelId): array
    {
        return self::$detailLayoutHook === null ? $layout : (self::$detailLayoutHook)($layout, $query, $modelId);
    }

    public function screenLayout(array $layout, array $query, ?string $modelId): array
    {
        return self::$screenLayoutHook === null ? $layout : (self::$screenLayoutHook)($layout, $query, $modelId);
    }

    public function defaults(array $given = []): array
    {
        return self::$defaults;
    }

    public function reactions(): array
    {
        return [
            'title' => fn(array $values): array => ['status' => 'titled ' . ($values['title'] ?? '')],
        ];
    }

    public function performCreate(array $data): Model
    {
        $tenantId = TenantHelper::requireTenantId();

        if (is_array($data['plan'] ?? null)) {
            $data['status'] = 'planned: ' . implode(', ', array_keys($data['plan']));
        }

        unset($data['plan']);
        $item = new ZzScreenItem();
        $item->forceFill(['tenant_id' => $tenantId, ...$data])->save();

        if ($item->title === 'Secret') {
            $this->answer('Zz created.', $item, [['label' => 'Code', 'value' => 'zz-1234', 'secret' => true]]);
        }

        return $item;
    }

    public function performUpdate(Model $record, array $data): Model
    {
        $record->fill($data)->save();

        return $record;
    }

    public function performDelete(Model $record): void
    {
        $record->delete();
    }
}
