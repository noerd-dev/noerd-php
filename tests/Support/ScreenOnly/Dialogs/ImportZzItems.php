<?php

declare(strict_types=1);

namespace Noerd\Tests\Support\ScreenOnly\Dialogs;

use Illuminate\Database\Eloquent\Model;
use Noerd\Helpers\TenantHelper;
use Noerd\Resources\Dialog;
use Noerd\Tests\Support\ScreenOnly\Resources\ZzScreenItemResource;
use Noerd\Tests\Support\ScreenOnly\ZzScreenItem;

final class ImportZzItems extends Dialog
{
    protected string $resource = ZzScreenItemResource::class;

    protected ?string $yaml = 'zzscreen::import-zz-items-dialog';

    public function description(): string
    {
        return 'Creates an item from a title; runs on no record.';
    }

    public function defaults(?Model $record): array
    {
        return ['title' => $this->argument('title')];
    }

    public function handle(string $title): void
    {
        ZzScreenItem::query()->forceCreate(['tenant_id' => TenantHelper::requireTenantId(), 'title' => $title]);
        $this->answer("Imported {$title}.");
    }
}
