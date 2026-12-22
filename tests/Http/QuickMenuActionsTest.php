<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Lint\ConfigLinter;
use Noerd\Models\NoerdLanguage;
use Noerd\Models\NoerdUser;
use Noerd\Resources\Core\NoerdLanguageResource;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Tests\TestCase;
use Symfony\Component\Yaml\Yaml;

uses(TestCase::class, RefreshDatabase::class);

/**
 * @param  list<array<string, mixed>>  $actions
 */
function zzQuickMenuWithActions(array $actions): void
{
    File::put(appConfigsPath('quick-menu.yml'), Yaml::dump(['buttons' => [['key' => 'zz.quick', 'actions' => $actions]]], 10, 2));
    StaticConfigHelper::flushRuntimeCaches();
}

beforeEach(function (): void {
    app(ResourceDirectory::class)->addNamespace('Noerd\\Tests\\Support\\LanguageSteps\\Resources');
    Route::middleware('noerd')->group(fn() => Route::noerd('zz-quick-languages', NoerdLanguageResource::class)->name('zz.quick-languages'));
    Route::getRoutes()->refreshNameLookups();

    $user = NoerdUser::factory()->adminUser()->create();
    $this->actingAs($user);
    $this->language = inTenant((int) $user->selected_tenant_id, fn(): NoerdLanguage => NoerdLanguage::query()->create([
        'code' => 'zq', 'name' => 'ZQ', 'is_active' => true, 'is_default' => false, 'sort_order' => 9,
    ]));
});

afterEach(function (): void {
    File::delete(appConfigsPath('quick-menu.yml'));
    StaticConfigHelper::flushRuntimeCaches();
});

it('runs an action only a button of the quick menu names', function (): void {
    zzQuickMenuWithActions([['resource' => 'noerd_language', 'action' => 'zz_ping_language']]);

    $this->postJson("/zz-quick-languages/{$this->language->id}/actions/zz_ping_language")
        ->assertOk()
        ->assertJsonPath('flash.message', "Pinged {$this->language->id}");
});

it('runs no action the quick menu names for another resource or not at all', function (array $actions): void {
    zzQuickMenuWithActions($actions);

    $this->postJson("/zz-quick-languages/{$this->language->id}/actions/zz_ping_language")->assertNotFound();
})->with([
    'another resource' => [[['resource' => 'noerd_tenant', 'action' => 'zz_ping_language']]],
    'no actions' => [[]],
]);

it('lints an action of the quick menu that names no resource or no action of it', function (): void {
    zzQuickMenuWithActions([
        ['resource' => 'zz_nothing', 'action' => 'zz_ping_language'],
        ['resource' => 'noerd_language', 'action' => 'zz_unknown'],
        ['resource' => 'noerd_language', 'action' => 'zz_ping_language'],
    ]);

    $issues = array_values(array_filter(
        app(ConfigLinter::class)->lint([appConfigsPath()]),
        fn(array $issue): bool => basename($issue['file']) === 'quick-menu.yml',
    ));

    expect(array_column($issues, 'severity', 'location'))->toBe([
        'buttons[0].actions[0]' => ConfigLinter::ERROR,
        'buttons[0].actions[1]' => ConfigLinter::ERROR,
    ]);
});
