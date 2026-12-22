<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Noerd\Models\NoerdLanguage;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Resources\Core\NoerdLanguageResource;
use Noerd\Resources\ResourceRegistry;
use Noerd\Tests\Support\SetupScreenLayouts;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, SetupScreenLayouts::class);

final class ZzChangingLanguageResource extends NoerdLanguageResource
{
    public static function ownsModel(): bool
    {
        return false;
    }

    public function reactions(): array
    {
        return [
            'code' => fn(array $values, ?Model $record): array => [
                'name' => 'Zz ' . mb_strtoupper((string) ($values['code'] ?? '')) . ($record === null ? '' : " #{$record->getKey()}"),
                'tenant_id' => 999,
            ],
        ];
    }
}

beforeEach(function (): void {
    $this->writeLanguageScreens();
    app(ResourceRegistry::class)->register(ZzChangingLanguageResource::class, 'zz_changing_language', [...NoerdLanguageResource::contract(), 'plural' => 'zz_changing_languages']);
    Route::middleware('noerd')->group(fn() => Route::noerd('zz-changing-languages', ZzChangingLanguageResource::class)->name('zz.changing-languages'));
    Route::getRoutes()->refreshNameLookups();

    $this->user = NoerdUser::factory()->adminUser()->create();
    $this->actingAs($this->user);
    NoerdLanguage::query()->delete();
    $this->language = NoerdLanguage::query()->create(['tenant_id' => $this->user->selected_tenant_id, 'code' => 'de', 'name' => 'Deutsch', 'is_active' => true, 'is_default' => true, 'sort_order' => 1]);
});

it('names the watched fields and where to report a change', function (): void {
    $detail = $this->get(route('zz.changing-languages.edit', ['modelId' => $this->language->id]))->assertOk()->inertiaProps('detail');

    expect($detail['form']['watch'])->toBe(['code'])
        ->and($detail['urls']['change'])->toBe(route('zz.changing-languages.changed', absolute: false));
});

it('answers the values to set, without a field the form may not write, and stores nothing', function (): void {
    $this->postJson(route('zz.changing-languages.changed'), ['field' => 'code', 'modelId' => $this->language->id, 'record' => ['code' => 'fr']])
        ->assertOk()
        ->assertExactJson(['values' => ['name' => "Zz FR #{$this->language->id}"]]);

    $this->postJson(route('zz.changing-languages.changed'), ['field' => 'code', 'record' => ['code' => 'it']])
        ->assertOk()
        ->assertJsonPath('values.name', 'Zz IT');

    expect($this->language->fresh()->name)->toBe('Deutsch');
});

it('knows no field without a reaction', function (): void {
    $this->postJson(route('zz.changing-languages.changed'), ['field' => 'name', 'record' => []])->assertNotFound();
});

it('knows no record of another tenant', function (): void {
    $foreign = inTenant(NoerdTenant::factory()->create(), fn() => NoerdLanguage::query()->create(['code' => 'zx', 'name' => 'Zx', 'is_active' => true, 'is_default' => false, 'sort_order' => 1]));

    $this->postJson(route('zz.changing-languages.changed'), ['field' => 'code', 'modelId' => $foreign->id, 'record' => ['code' => 'en']])->assertNotFound();
});
