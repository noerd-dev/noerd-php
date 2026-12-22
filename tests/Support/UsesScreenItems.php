<?php

declare(strict_types=1);

namespace Noerd\Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Tests\Support\ScreenOnly\Resources\ZzScreenItemResource;

/**
 * The resource `zz_screen_item` with its table; each test writes the screens it needs.
 */
trait UsesScreenItems
{
    protected function setUpUsesScreenItems(): void
    {
        Schema::create('zz_screen_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->foreignId('zz_parent_id')->nullable();
            $table->string('title');
            $table->string('status')->nullable();
            $table->integer('amount')->default(0);
            $table->integer('sort')->nullable();
            $table->date('due_on')->nullable();
            $table->timestamps();
        });
        $this->reopenTransaction();

        app(ResourceDirectory::class)->addNamespace('Noerd\\Tests\\Support\\ScreenOnly\\Resources');
    }

    protected function tearDownUsesScreenItems(): void
    {
        ZzScreenItemResource::$operations = ['list', 'get', 'create', 'update'];
        ZzScreenItemResource::$defaults = [];
        Schema::dropIfExists('zz_screen_items');
        File::deleteDirectory(appConfigsPath('zzscreen'));
        app(ResourceDirectory::class)->forget();
        StaticConfigHelper::flushRuntimeCaches();
    }

    /**
     * Write the list and the form of the item, each showing its title unless the test names more.
     *
     * @param  array<string, mixed>  $list
     * @param  array<string, mixed>  $detail
     */
    protected function writeItemScreens(array $list = [], array $detail = []): void
    {
        writeScreenYaml('zzscreen::zz-screen-items-list', ['columns' => [['field' => 'title', 'label' => 'Title']], ...$list]);
        writeScreenYaml('zzscreen::zz-screen-item-detail', ['fields' => [['field' => 'title', 'type' => 'text']], ...$detail], 'detail');
        StaticConfigHelper::flushRuntimeCaches();
    }

    /**
     * Serve the item at /zz-items under the names `zz.items.*`.
     */
    protected function routeItems(): void
    {
        Route::middleware('noerd')->group(fn() => Route::noerd('zz-items', ZzScreenItemResource::class)->name('zz.items'));
        Route::getRoutes()->refreshNameLookups();
    }

    /**
     * What the form at this address hands to each field the element draws.
     *
     * @return list<array<string, mixed>>
     */
    protected function elementProps(string $url, string $element): array
    {
        $found = [];
        $collect = function (array $node) use (&$collect, &$found, $element): void {
            if (($node['element'] ?? null) === $element) {
                $found[] = $node['extra'];
            }

            array_map($collect, array_filter($node, is_array(...)));
        };
        $collect(json_decode((string) json_encode($this->get($url)->assertOk()->inertiaProps('detail')), true));

        return $found;
    }
}
