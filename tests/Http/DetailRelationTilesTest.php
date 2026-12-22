<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Noerd\Models\NoerdLanguage;
use Noerd\Models\NoerdUser;
use Noerd\Resources\Core\NoerdLanguageResource;
use Noerd\Resources\ResourceRegistry;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

final class ZzTileLanguage extends NoerdLanguage
{
    protected $table = 'noerd_languages';

    public function siblings(): HasMany
    {
        return $this->hasMany(NoerdLanguage::class, 'tenant_id', 'tenant_id');
    }

    public function activeSiblings(): Builder
    {
        return NoerdLanguage::query()->where('tenant_id', $this->tenant_id)->where('is_active', true);
    }
}

final class ZzTileLanguageResource extends NoerdLanguageResource
{
    public static function model(): string
    {
        return ZzTileLanguage::class;
    }

    public static function ownsModel(): bool
    {
        return false;
    }
}

/**
 * @param  list<array<string, mixed>>  $relations
 * @return list<array<string, mixed>>
 */
function zzTiles(string $url, array $relations): array
{
    fakeScreenLayout('noerd::setup-language-detail', ['relations' => $relations]);

    return test()->get($url)->assertOk()->inertiaProps('detail.form.relations');
}

beforeEach(function (): void {
    app(ResourceRegistry::class)->register(ZzTileLanguageResource::class, 'zz_tile_language', [
        'plural' => 'zz_tile_languages',
        'label' => 'tile language',
        'fields' => ['code' => ['type' => 'string'], 'name' => ['type' => 'string'], 'is_active' => ['type' => 'boolean']],
    ]);
    Route::middleware('noerd')->group(fn() => Route::noerd('zz-tiles', ZzTileLanguageResource::class)->name('zz.tiles'));
    Route::getRoutes()->refreshNameLookups();

    $user = NoerdUser::factory()->adminUser()->create();
    $this->actingAs($user);

    NoerdLanguage::query()->delete();
    foreach (['de', 'en', 'fr'] as $sort => $code) {
        NoerdLanguage::query()->create(['tenant_id' => $user->selected_tenant_id, 'code' => $code, 'name' => $code, 'is_active' => $sort === 0, 'is_default' => $sort === 0, 'sort_order' => $sort]);
    }
    $this->german = NoerdLanguage::query()->where('code', 'de')->sole();
    $this->siblings = ['label' => 'Siblings', 'icon' => 'users', 'route' => 'zz.tiles.index', 'arguments' => ['language_id' => '$modelId'], 'relation' => 'siblings'];
});

it('counts the relation of a tile and links the page it opens', function (): void {
    $tiles = zzTiles("/zz-tiles/{$this->german->id}/edit", [
        $this->siblings,
        ['label' => 'Zz active', 'route' => 'zz.tiles.index', 'relation' => 'activeSiblings', 'showIf' => 'is_active'],
        ['label' => 'Plain', 'route' => 'zz.tiles.index'],
    ]);

    expect($tiles)->toHaveCount(3)
        ->and($tiles[0])->toMatchArray(['key' => 'relation-0', 'label' => 'Siblings', 'icon' => 'users', 'count' => 3, 'url' => "/zz-tiles?language_id={$this->german->id}", 'show' => null])
        ->and($tiles[1])->toMatchArray(['key' => 'relation-1', 'label' => 'Zz active', 'icon' => null, 'count' => 1, 'show' => [['path' => 'is_active', 'value' => null, 'negate' => false]]])
        ->and($tiles[2])->toMatchArray(['key' => 'relation-2', 'label' => 'Plain', 'count' => null]);
});

it('never calls a method that is no relation', function (): void {
    $tiles = zzTiles("/zz-tiles/{$this->german->id}/edit", [['label' => 'Delete', 'route' => 'zz.tiles.index', 'relation' => 'delete']]);

    expect($tiles[0]['count'])->toBeNull()
        ->and($this->german->fresh())->not->toBeNull();
});

it('counts the records of a resource', function (string $resource, ?int $count): void {
    $tiles = zzTiles("/zz-tiles/{$this->german->id}/edit", [['key' => 'zz.languages', 'label' => 'Languages', 'route' => 'zz.tiles.index', 'count' => ['resource' => $resource]]]);

    expect($tiles)->toHaveCount(1)
        ->and($tiles[0])->toMatchArray(['key' => 'zz.languages', 'count' => $count]);
})->with([
    'a resource' => ['noerd_language', 3],
    'no resource of the installation' => ['zz_nothing', null],
]);

it('leaves out a tile that opens nothing for the person', function (array $tile): void {
    Route::middleware(['noerd', 'noerd.app:zzlocked'])->get('/zz-locked', fn(): string => 'locked')->name('zz.locked.index');
    Route::getRoutes()->refreshNameLookups();

    expect(zzTiles("/zz-tiles/{$this->german->id}/edit", [$tile]))->toBe([]);
})->with([
    'a route nobody registered' => [['label' => 'Nowhere', 'route' => 'zz.nowhere.index', 'relation' => 'siblings']],
    'no route' => [['label' => 'Unlinked', 'relation' => 'siblings']],
    'a page of an app the person may not use' => [['label' => 'Locked', 'route' => 'zz.locked.index', 'relation' => 'siblings']],
]);

it('shows the tiles on the record to read as well, and none on the form of a new one', function (): void {
    expect(zzTiles("/zz-tiles/{$this->german->id}", [$this->siblings]))->toHaveCount(1)
        ->and(zzTiles('/zz-tiles/create', [$this->siblings]))->toBe([]);
});
