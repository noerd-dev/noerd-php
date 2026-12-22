<?php

declare(strict_types=1);

namespace Noerd\Tests\Support;

use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Helpers\TenantHelper;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceRegistry;
use Noerd\Tests\Support\ScreenOnly\Dialogs\GreetZzItem;
use Noerd\Tests\Support\ScreenOnly\Resources\ZzScreenItemResource;
use Noerd\Tests\Support\ScreenOnly\ZzScreenItem;

/**
 * The screens and records of `zz_screen_item` in the tenant of the signed-in person.
 */
trait ServesScreenItems
{
    use UsesScreenItems;

    protected function tearDownServesScreenItems(): void
    {
        ZzScreenItemResource::$listLayoutHook = null;
        ZzScreenItemResource::$detailLayoutHook = null;
        ZzScreenItemResource::$screenLayoutHook = null;
        GreetZzItem::$unavailable = null;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function writeItemList(array $config = [], ?string $view = null): void
    {
        $this->writeItemScreen('zz-screen-items-list' . ($view === null ? '' : "--{$view}"), ['columns' => [['field' => 'title', 'label' => 'Title']], ...$config], 'list');
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function writeItemDetail(array $config = []): void
    {
        $this->writeItemScreen('zz-screen-item-detail', ['fields' => [['field' => 'title', 'type' => 'text'], ['field' => 'status', 'type' => 'text']], ...$config], 'detail');
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, mixed>  $config
     */
    protected function writeItemDialog(string $dialog, array $fields, array $config = []): void
    {
        $this->writeItemScreen(str_replace('_', '-', $dialog) . '-dialog', ['fields' => $fields, ...$config], 'dialog');
    }

    /**
     * @param  array<string, mixed>  $values
     */
    protected function screenItem(string $title = 'First', array $values = []): ZzScreenItem
    {
        return ZzScreenItem::query()->forceCreate(['tenant_id' => TenantHelper::requireTenantId(), 'title' => $title, ...$values]);
    }

    protected function itemContext(string $channel = ResourceContext::MCP): ResourceContext
    {
        return new ResourceContext(TenantHelper::requireTenantId(), $channel, user: NoerdAuth::user());
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  'list'|'detail'|'dialog'  $viewType
     */
    private function writeItemScreen(string $name, array $config, string $viewType): void
    {
        writeScreenYaml("zzscreen::{$name}", $config, $viewType);
        app(ResourceDirectory::class)->forget();
        app(ResourceRegistry::class)->forget('zz_screen_item');
        StaticConfigHelper::flushRuntimeCaches();
    }
}
