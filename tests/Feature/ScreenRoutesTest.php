<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\CompiledRouteCollection;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Noerd\Data\Screen;
use Noerd\Enums\ScreenKind;
use Noerd\Http\ResourceRoutes;
use Noerd\Models\NoerdSettings;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Services\ScreenResolverService;
use Noerd\Settings\Settings;
use Noerd\Settings\SettingsRegistry;
use Noerd\Tests\Support\ResourceNamespace;
use Noerd\Tests\Support\ScreenOnly\Dashboards\ZzScreenDashboard;
use Noerd\Tests\Support\ScreenOnly\Resources\ZzScreenItemResource;
use Noerd\Tests\Support\ScreenOnly\ZzScreenItem;
use Noerd\Tests\Support\ServesScreenItems;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, ServesScreenItems::class);

final class ZzScreenSettings extends Settings
{
    protected ?string $yaml = 'zzscreen::zz-screen-settings-page';

    public function model(): string
    {
        return NoerdSettings::class;
    }
}

/**
 * @param  Closure(): mixed  $routes
 */
function zzScreenRoutes(Closure $routes): void
{
    Route::middleware('noerd')->group($routes);
    Route::getRoutes()->refreshNameLookups();
}

/**
 * @return Collection<int, RegisteredRoute>
 */
function zzRoutesBelow(string $base): Collection
{
    return collect(Route::getRoutes()->getRoutes())->filter(fn(RegisteredRoute $route): bool => str_starts_with((string) $route->getName(), "{$base}."))->values();
}

beforeEach(function (): void {
    actingAsNoerdUserForApp('ZZSCREEN');
    $this->writeItemList();
    $this->writeItemDetail();
    $this->screenResolverService = app(ScreenResolverService::class);
});

describe('the class of a line', function (): void {
    it('names the screens and pages of a resource, settings and a dashboard', function (): void {
        app(SettingsRegistry::class)->register('zz-screen', ZzScreenSettings::class);

        expect($this->screenResolverService->ofClass(ZzScreenItemResource::class))->toEqual([
            new Screen(ScreenKind::List, 'zzscreen/ZzScreenItemsList', ZzScreenItemResource::class, ZzScreenItemResource::class),
            new Screen(ScreenKind::Detail, 'zzscreen/ZzScreenItemDetail', ZzScreenItemResource::class, ZzScreenItemResource::class),
        ])
            ->and($this->screenResolverService->ofClass(ZzScreenSettings::class))->toEqual([new Screen(ScreenKind::Settings, 'zzscreen/ZzScreenSettingsPage', ZzScreenSettings::class, settings: 'zz-screen')])
            ->and($this->screenResolverService->ofClass(ZzScreenDashboard::class))->toEqual([new Screen(ScreenKind::Dashboard, 'zzscreen/ZzScreenDashboard', ZzScreenDashboard::class)]);
    });

    it('is refused while it has no screen', function (string $class): void {
        expect(fn() => zzScreenRoutes(fn() => Route::noerd('zz-items', $class)))
            ->toThrow(InvalidArgumentException::class, 'Route::noerd() takes the class of a resource, settings (or the tenant singleton they store), dashboard, custom page or dialog without a resource');
    })->with([
        'a page' => 'zzscreen/ZzScreenItemsList',
        'a model' => ZzScreenItem::class,
    ]);

    it('may be the tenant singleton of settings, under the app of its YAML', function (): void {
        writeScreenYaml('zzscreen::zz-alone', ['fields' => []], 'settings');
        $settingsRegistry = new SettingsRegistry();

        expect($settingsRegistry->add(NoerdSettings::class, 'zzscreen::zz-alone'))->toBe('zzscreen')
            ->and($settingsRegistry->add(NoerdSettings::class, 'zzscreen::zz-second'))->toBe('zz-second')
            ->and($settingsRegistry->keyOf(NoerdSettings::class))->toBe('zzscreen');
    });

    it('is refused as settings without a YAML', function (): void {
        $settings = new class extends Settings {
            public function model(): string
            {
                return NoerdSettings::class;
            }
        };

        $this->screenResolverService->ofClass($settings::class);
    })->throws(InvalidArgumentException::class, 'have no YAML');
});

describe('a resource', function (): void {
    it('gets the routes of its list and of its form under one name base', function (): void {
        zzScreenRoutes(fn() => Route::noerd('zz-items', ZzScreenItemResource::class));

        expect(zzRoutesBelow('zz-items')->map->getName()->sort()->values()->all())->toBe([
            'zz-items.action', 'zz-items.bulk', 'zz-items.changed', 'zz-items.create', 'zz-items.destroy',
            'zz-items.dialog', 'zz-items.dialog.store', 'zz-items.edit', 'zz-items.index', 'zz-items.lookup', 'zz-items.reorder', 'zz-items.show', 'zz-items.store',
            'zz-items.type-dialog', 'zz-items.type-dialog.store', 'zz-items.type-lookup', 'zz-items.update',
        ])
            ->and(ResourceRoutes::resourceKeyOf(Route::getRoutes()->getByName('zz-items.index')))->toBe('zz_screen_item')
            ->and(ResourceRoutes::baseOf('zz_screen_item'))->toBe('zz-items');
    });

    it('shows its list and its form on the pages named after their YAML', function (): void {
        zzScreenRoutes(fn() => Route::noerd('zz-items', ZzScreenItemResource::class));
        $item = $this->screenItem();

        $this->get('/zz-items')->assertOk()->assertInertia(fn(AssertableInertia $page) => $page->component('zzscreen/ZzScreenItemsList'));
        $this->get('/zz-items/create')->assertOk()->assertInertia(fn(AssertableInertia $page) => $page->component('zzscreen/ZzScreenItemDetail'));
        $this->get("/zz-items/{$item->id}/edit")->assertOk()->assertInertia(fn(AssertableInertia $page) => $page->where('detail.record.title', 'First'));
        $this->get('/zz-items/abc')->assertNotFound();
    });

    it('takes another name base and hands every option to every route', function (): void {
        zzScreenRoutes(fn() => Route::noerd('zz-items', ZzScreenItemResource::class)->name('zz.things')->middleware('throttle:60,1'));

        expect(zzRoutesBelow('zz.things'))->toHaveCount(17)
            ->and(zzRoutesBelow('zz.things')->every(fn(RegisteredRoute $route): bool => in_array('throttle:60,1', $route->gatherMiddleware(), true)))->toBeTrue();

        $this->post(route('zz.things.store'), ['record' => ['title' => 'New']])
            ->assertRedirect(route('zz.things.edit', ['modelId' => ZzScreenItem::query()->sole()->id]));
    });

    it('leaves out the routes a line excepts', function (): void {
        zzScreenRoutes(fn() => Route::noerd('zz-items', ZzScreenItemResource::class)->except(['create', 'store', 'edit', 'update', 'destroy', 'changed']));

        expect(zzRoutesBelow('zz-items')->map->getName()->all())->toContain('zz-items.index', 'zz-items.show')
            ->not->toContain('zz-items.create', 'zz-items.store', 'zz-items.edit', 'zz-items.update', 'zz-items.destroy', 'zz-items.changed');

        $this->get(route('zz-items.show', ['modelId' => $this->screenItem()->id]))->assertOk()->assertInertia(fn(AssertableInertia $page) => $page->component('zzscreen/ZzScreenItemDetail'));
    });

    it('keeps the name and the prefix of the group', function (): void {
        zzScreenRoutes(fn() => Route::prefix('admin')->as('admin.')->group(fn() => Route::noerd('zz-items', ZzScreenItemResource::class)));

        $route = Route::getRoutes()->getByName('admin.zz-items.index');

        expect($route->uri())->toBe('admin/zz-items')
            ->and(Screen::fromRoute($route)->base)->toBe('admin.zz-items');
    });

    it('refuses a second resource under the name base of the first', function (): void {
        $namespace = ResourceNamespace::of(['ZzOtherResource' => ['model' => ZzScreenItem::class, 'list' => 'zzscreen::zz-others-list']]);
        app(ResourceDirectory::class)->addNamespace($namespace);

        expect(fn() => zzScreenRoutes(function () use ($namespace): void {
            Route::noerd('zz-items', ZzScreenItemResource::class);
            Route::noerd('zz-items', "{$namespace}\\ZzOtherResource");
        }))->toThrow(InvalidArgumentException::class, "give {$namespace}\\ZzOtherResource another name base");
    });

    it('keeps its screen through the route cache', function (): void {
        zzScreenRoutes(fn() => Route::noerd('zz-items', ZzScreenItemResource::class));

        $collection = new RouteCollection();
        zzRoutesBelow('zz-items')->each(fn(RegisteredRoute $route) => $collection->add($route));
        $compiled = $collection->compile();
        $cached = (new CompiledRouteCollection($compiled['compiled'], $compiled['attributes']))->setRouter(app('router'))->setContainer(app());

        expect(Screen::fromRoute($cached->getByName('zz-items.index')))->toEqual(new Screen(ScreenKind::List, 'zzscreen/ZzScreenItemsList', ZzScreenItemResource::class, ZzScreenItemResource::class, base: 'zz-items'));
    });
});

describe('a dashboard', function (): void {
    beforeEach(fn() => zzScreenRoutes(fn() => Route::noerd('zzscreen', ZzScreenDashboard::class)));

    it('shows its sections and its props on the page named after its YAML', function (): void {
        writeScreenYaml('zzscreen::zz-screen-dashboard', ['title' => 'Zz start'], 'dashboard');

        $this->get(route('zzscreen'))
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->component('zzscreen/ZzScreenDashboard')
                ->where('dashboard.title', 'Zz start')
                ->where('dashboard.sections.0.cards.0.value', '3')
                ->where('intro', 'Hello'));
    });

    it('is no page while its YAML is missing', function (): void {
        $this->get(route('zzscreen'))->assertNotFound();
    });
});
