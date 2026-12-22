<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Noerd\Enums\Profile;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdSettings;
use Noerd\Models\NoerdTenant;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceGateway;
use Noerd\Services\ScreenAccessService;
use Noerd\Settings\Settings;
use Noerd\Settings\SettingsGateway;
use Noerd\Settings\SettingsRegistry;
use Noerd\Tests\Support\ScreenOnly\Dashboards\ZzScreenDashboard;
use Noerd\Tests\Support\ScreenOnly\Resources\ZzScreenItemResource;
use Noerd\Tests\Support\ServesScreenItems;
use Noerd\Tests\TestCase;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

uses(TestCase::class, RefreshDatabase::class, ServesScreenItems::class);

final class ZzGuardedSettings extends Settings
{
    protected ?string $yaml = 'zzscreen::zz-guarded-settings-page';

    public function model(): string
    {
        return NoerdSettings::class;
    }

    public function layout(): array
    {
        return ['title' => 'Zz settings', 'fields' => [['field' => 'currency', 'type' => 'text']]];
    }
}

/**
 * @param  array<string, mixed>  $access
 */
function zzGuardSettings(array $access): void
{
    writeScreenYaml('zzscreen::zz-guarded-settings-page', $access, 'settings');
    StaticConfigHelper::flushRuntimeCaches();
}

function zzActAsAdministrator(): void
{
    test()->actingAs(createNoerdUserForApp('ZZSCREEN', profile: Profile::Admin), NoerdAuth::GUARD);
}

beforeEach(function (): void {
    $this->user = actingAsNoerdUserForApp('ZZSCREEN');
    ensureTenantApp('ZZOTHER');

    $this->writeItemList(['apps' => ['ZZSCREEN']]);
    $this->writeItemDetail(['apps' => ['ZZSCREEN']]);
    writeScreenYaml('zzscreen::zz-screen-dashboard', ['apps' => ['ZZSCREEN']], 'dashboard');

    $this->routeItems();
    Route::middleware('noerd')->group(fn() => Route::noerd('zz-screen', ZzScreenDashboard::class)->name('zz.screen'));
    Route::getRoutes()->refreshNameLookups();
});

afterEach(function (): void {
    File::deleteDirectory(appConfigsPath('zzother'));
});

describe('a page', function (): void {
    it('sends a guest to the login', function (): void {
        auth(NoerdAuth::GUARD)->logout();

        $this->get(route('zz.items.index'))->assertRedirect(route('noerd.login'));
    });

    it('opens to whoever may use one of its apps, and selects that app', function (): void {
        NoerdTenant::query()->findOrFail($this->user->selected_tenant_id)->assignApp(ensureTenantApp('ZZOTHER'));

        $this->withSession(['noerd.selected_app' => 'ZZOTHER'])->get(route('zz.items.index'))->assertOk();

        expect(TenantHelper::getSelectedApp())->toBe('ZZSCREEN');
    });

    it('is refused while the tenant does not run its app', function (): void {
        $this->writeItemList(['apps' => ['ZZOTHER']]);
        writeScreenYaml('zzscreen::zz-screen-dashboard', ['apps' => ['ZZOTHER']], 'dashboard');
        StaticConfigHelper::flushRuntimeCaches();

        $this->get(route('zz.items.index'))->assertForbidden();
        $this->get(route('zz.screen'))->assertForbidden();
    });

    it('follows the detail YAML as a form and the list YAML as a list', function (): void {
        $this->writeItemDetail(['apps' => ['ZZOTHER']]);

        $this->get(route('zz.items.index'))->assertOk();
        $this->get(route('zz.items.edit', ['modelId' => $this->screenItem()->id]))->assertForbidden();
    });

    it('is refused while its YAML names no rule, and does not exist without a YAML', function (): void {
        putScreenYaml(appConfigsPath('zzscreen/lists/zz-screen-items-list.yml'), "title: Zz\ncolumns:\n  - field: title\n");
        StaticConfigHelper::flushRuntimeCaches();

        $this->get(route('zz.items.index'))->assertForbidden();

        File::delete([appConfigsPath('zzscreen/lists/zz-screen-items-list.yml'), appConfigsPath('zzscreen/details/zz-screen-item-detail.yml')]);
        StaticConfigHelper::flushRuntimeCaches();

        $this->get(route('zz.items.index'))->assertNotFound();
    });

    it('stays closed while its YAML cannot be read, reporting the file once', function (): void {
        Exceptions::fake();
        $file = appConfigsPath('zzscreen/dashboards/zz-screen-dashboard.yml');
        File::put($file, "apps: [ZZSCREEN\ntitle: 'Zz");
        StaticConfigHelper::flushRuntimeCaches();

        $this->get(route('zz.screen'))->assertForbidden();

        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn(ParseException $exception): bool => str_contains($exception->getMessage(), $file));
    });

    it('opens to every member, or to administrators alone', function (): void {
        $this->writeItemList(['access' => 'members']);
        $this->get(route('zz.items.index'))->assertOk();

        $this->writeItemList(['access' => 'admin']);
        $this->get(route('zz.items.index'))->assertForbidden();

        zzActAsAdministrator();
        $this->get(route('zz.items.index'))->assertOk();
    });

    it('opens for the administrators of an app only where the tenant runs the app', function (): void {
        $this->writeItemList(['apps' => ['ZZSCREEN'], 'access' => 'admin']);
        $this->get(route('zz.items.index'))->assertForbidden();

        zzActAsAdministrator();
        $this->get(route('zz.items.index'))->assertOk();

        $this->writeItemList(['apps' => ['ZZOTHER'], 'access' => 'admin']);
        $this->get(route('zz.items.index'))->assertForbidden();
    });

    it('keeps the setup beside it while it is for administrators and names no app', function (): void {
        zzActAsAdministrator();
        $this->writeItemList(['access' => 'admin']);
        $this->withSession(['noerd.selected_app' => 'ZZSCREEN'])->get(route('zz.items.index'))->assertOk();

        expect(TenantHelper::getSelectedApp())->toBe(TenantHelper::SETUP_APP);

        $this->writeItemList(['apps' => ['ZZSCREEN'], 'access' => 'admin']);
        $this->withSession(['noerd.selected_app' => 'ZZOTHER'])->get(route('zz.items.index'))->assertOk();

        expect(TenantHelper::getSelectedApp())->toBe('ZZSCREEN');
    });

    it('follows the YAML of its owner, not a copy in another app folder nor a view of the list', function (): void {
        $this->writeItemList(['access' => 'admin']);
        $this->writeItemList(['access' => 'members'], 'cards');
        writeScreenYaml('zzother::zz-screen-items-list', ['access' => 'members', 'columns' => []]);
        StaticConfigHelper::flushRuntimeCaches();

        $this->get(route('zz.items.index'))->assertForbidden();
        $this->get(route('zz.items.index', ['view' => 'cards']))->assertForbidden();
    });

    it('does not exist as an empty form while the resource offers no create', function (): void {
        ZzScreenItemResource::$operations = ['list', 'get'];

        $this->get(route('zz.items.create'))->assertNotFound();
    });
});

describe('an entry of the navigation', function (): void {
    it('leads only to a screen the person may use', function (): void {
        $screenAccessService = app(ScreenAccessService::class);

        expect($screenAccessService->allowsRoute('zz.items.index'))->toBeTrue();

        $this->writeItemList(['apps' => ['ZZOTHER']]);

        expect($screenAccessService->allowsRoute('zz.items.index'))->toBeFalse()
            ->and($screenAccessService->allowsRoute('zz.items.create'))->toBeTrue();
    });

    it('leads to a route without a screen by the middleware that guards it', function (string $middleware, bool $member, bool $administrator): void {
        Route::get('zz-own', fn(): string => '')->middleware(['noerd', $middleware])->name('zz.own');
        Route::getRoutes()->refreshNameLookups();
        $screenAccessService = app(ScreenAccessService::class);

        expect($screenAccessService->allowsRoute('zz.own'))->toBe($member);

        zzActAsAdministrator();

        expect($screenAccessService->allowsRoute('zz.own'))->toBe($administrator);
    })->with([
        'no guard of its own' => ['throttle:60,1', true, true],
        'an app the tenant runs' => ['noerd.app:zzscreen', true, true],
        'one of several apps' => ['noerd.app:zzother,zzscreen', true, true],
        'an app the tenant does not run' => ['noerd.app:zzother', false, false],
        'the setup' => ['noerd.setup', false, true],
    ]);

    it('is checked without reading the membership and the apps for each', function (): void {
        ensureTenantApp('ZZSCREEN', ['route' => 'zz.screen']);
        TenantHelper::setSelectedApp('ZZSCREEN');
        $queries = function (int $entries): int {
            File::put(appConfigsPath('zzscreen/navigation.yml'), Yaml::dump([
                'blocks' => [['title' => 'Zz', 'entries' => array_map(
                    fn(int $i): array => ['title' => "Entry {$i}", 'route' => $i % 2 === 0 ? 'zz.screen' : 'zz.items.index'],
                    range(1, $entries),
                )]],
            ], 8));
            StaticConfigHelper::flushRuntimeCaches();
            app()->forgetScopedInstances();
            DB::flushQueryLog();
            DB::enableQueryLog();

            $this->get(route('zz.screen'))->assertOk()
                ->assertInertia(fn(AssertableInertia $page) => $page->has('shell.navigation.blocks.0.entries', $entries));

            return count(DB::getQueryLog());
        };

        $queries(2);

        expect($queries(12))->toBe($queries(2));
    });
});

describe('the same rule on every channel', function (): void {
    beforeEach(function (): void {
        $this->item = $this->screenItem();
        $this->gateway = app(ResourceGateway::class);
    });

    it('follows the YAML of the operation', function (string $channel): void {
        $this->writeItemDetail(['apps' => ['ZZOTHER']]);

        expect($this->gateway->list('zz_screen_item', $this->itemContext($channel))->total())->toBe(1)
            ->and(fn() => $this->gateway->read('zz_screen_item', $this->itemContext($channel), $this->item->id))->toThrow(AuthorizationException::class);
    })->with([ResourceContext::SCREEN, ResourceContext::API, ResourceContext::MCP]);

    it('is narrowed by the dialog of a step only while its YAML names a rule', function (): void {
        $this->writeItemDetail(['apps' => ['ZZSCREEN'], 'actions' => [['label' => 'Archive', 'dialog' => 'archive_zz_item']]]);
        $archive = fn(): mixed => $this->gateway->act('zz_screen_item', 'archive_zz_item', $this->itemContext(), $this->item->id, ['reason' => 'old']);
        $this->writeItemDialog('archive_zz_item', [['field' => 'reason', 'type' => 'text']], ['access' => 'admin']);

        expect($archive)->toThrow(AuthorizationException::class);

        putScreenYaml(appConfigsPath('zzscreen/dialogs/archive-zz-item-dialog.yml'), "title: Archive\nfields:\n  - field: reason\n    type: text\n");
        StaticConfigHelper::flushRuntimeCaches();
        $archive();

        expect($this->item->refresh()->status)->toBe('old');
    });

    it('guards the settings by their YAML', function (): void {
        app(SettingsRegistry::class)->register('zz-guarded', ZzGuardedSettings::class);
        $read = fn(): array => app(SettingsGateway::class)->read('zz-guarded', $this->itemContext(ResourceContext::SCREEN));

        expect($read)->toThrow(InvalidArgumentException::class);

        zzGuardSettings(['apps' => ['ZZOTHER']]);

        expect($read)->toThrow(AuthorizationException::class);

        zzGuardSettings(['apps' => ['ZZSCREEN']]);

        expect($read())->toBeArray();
    });
});
