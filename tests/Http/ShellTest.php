<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia;
use Noerd\Contracts\DynamicNavigationProviderContract;
use Noerd\Enums\Profile;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\ShellState;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdApp;
use Noerd\Models\NoerdLanguage;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Services\DynamicNavigationRegistryService;
use Noerd\Shell\ShellRegistry;
use Noerd\Tests\TestCase;
use Symfony\Component\Yaml\Yaml;

uses(TestCase::class, RefreshDatabase::class);

describe('the tenant switch', function (): void {
    beforeEach(function (): void {
        $this->user = NoerdUser::factory()->withExampleTenant()->create();
        $this->other = NoerdTenant::factory()->create();
        $this->user->tenants()->attach($this->other->id);
        $this->actingAs($this->user);
    });

    it('selects another tenant of the person and leads to the apps', function (): void {
        $this->post(route('noerd.tenants.switch'), ['tenant' => $this->other->id])
            ->assertRedirect(route('noerd.apps', absolute: false));

        expect(TenantHelper::getSelectedTenantId())->toBe($this->other->id);
    });

    it('refuses a tenant the person does not belong to', function (): void {
        $this->post(route('noerd.tenants.switch'), ['tenant' => NoerdTenant::factory()->create()->id])->assertForbidden();

        expect(TenantHelper::getSelectedTenantId())->toBe($this->user->selected_tenant_id);
    });

    it('stays on a page of the shell and leaves every other one', function (string $referer, string $route): void {
        $this->withHeader('Referer', $referer)
            ->post(route('noerd.tenants.switch'), ['tenant' => $this->other->id])
            ->assertRedirect(route($route, absolute: false));
    })->with([
        'a page of the shell, without its query' => [fn(): string => route('noerd.profile') . '?kept=no', 'noerd.profile'],
        'a page of another host' => ['https://evil.example/phish', 'noerd.apps'],
    ]);

    it('offers the page a module registered for a new tenant to whoever may create one', function (): void {
        config(['noerd.tenants.enabled' => true]);
        $admin = NoerdUser::factory()->adminUser()->create();
        $tenants = fn(NoerdUser $user): ?array => $this->actingAs($user)->get(route('noerd.apps'))->assertOk()->inertiaProps('shell.tenants');

        expect($tenants($admin))->toBeNull();

        app(ShellRegistry::class)->tenantCreation(fn(NoerdUser $user): string => '/zz/new-tenant');

        expect($tenants($admin)['createUrl'])->toBe('/zz/new-tenant')
            ->and($tenants($this->user)['createUrl'])->toBeNull();
    });

    it('leaves out the page for a new tenant when it fails', function (): void {
        app(ShellRegistry::class)->tenantCreation(fn(): string => throw new RuntimeException('zz'));

        expect(app(ShellRegistry::class)->tenantCreationUrl($this->user))->toBeNull();
    });
});

describe('the layout preferences', function (): void {
    beforeEach(function (): void {
        $this->actingAs(NoerdUser::factory()->withExampleTenant()->create());
    });

    it('remembers the sidebar', function (): void {
        $this->postJson(route('noerd.shell.state'), ['sidebar' => false])->assertNoContent();

        expect(ShellState::sidebarVisible())->toBeFalse();
    });

    it('offers the app bar while the installation shows it', function (bool $hidden, bool $shown): void {
        config(['noerd.sidebar.hide_app_bar' => $hidden]);
        $this->postJson(route('noerd.shell.state'), ['appbar' => true])->assertNoContent();

        $this->get(route('noerd.apps'))->assertInertia(fn(AssertableInertia $page) => $page
            ->where('shell.appBarEnabled', $shown)
            ->where('shell.showAppbar', $shown));
    })->with([
        'shown' => [false, true],
        'hidden by the installation' => [true, false],
    ]);

    it('keeps the configured width of the navigation', function (): void {
        config(['noerd.sidebar.navigation_width' => '320px']);
        $this->postJson(route('noerd.shell.state'), ['navigationWidth' => '450px'])->assertNoContent();

        $this->get(route('noerd.apps'))->assertInertia(fn(AssertableInertia $page) => $page->where('shell.navigationWidth', '320px'));
    });
});

describe('opening an app', function (): void {
    beforeEach(function (): void {
        Route::get('zz-opened', fn(): string => 'ok')->name('zz.opened');
        Route::getRoutes()->refreshNameLookups();
        $this->actingAs(createNoerdUserForApp('ZZOPENED', appAttributes: ['route' => 'zz.opened', 'is_active' => true]));
    });

    it('selects the app and leads to its start page, whatever case the address is in', function (): void {
        TenantHelper::setSelectedApp(TenantHelper::HOME_APP);

        $this->post(route('noerd.apps.open', ['app' => 'zzopened']))->assertRedirect(route('zz.opened'));

        expect(TenantHelper::getSelectedApp())->toBe('ZZOPENED');
    });

    it('refuses an app the tenant does not have', function (): void {
        $this->post(route('noerd.apps.open', ['app' => 'ZZ-NO-SUCH-APP']))->assertForbidden();
    });

    it('refuses an app that is hidden, inactive or denied', function (Closure $close): void {
        $close(TenantHelper::getSelectedTenant(), NoerdApp::query()->firstWhere('name', 'ZZOPENED'));
        TenantHelper::clearCache();

        $this->post(route('noerd.apps.open', ['app' => 'ZZOPENED']))->assertForbidden();
    })->with([
        'hidden' => [fn(NoerdTenant $tenant, NoerdApp $app) => $tenant->tenantApps()->updateExistingPivot($app->id, ['is_hidden' => true])],
        'inactive' => [fn(NoerdTenant $tenant, NoerdApp $app) => $app->update(['is_active' => false])],
        'denied' => [fn(NoerdTenant $tenant, NoerdApp $app) => Gate::define(AccessHelper::APP_GATE, fn(): bool => false)],
    ]);

    it('finds no app whose start page is not installed', function (): void {
        NoerdApp::query()->where('name', 'ZZOPENED')->update(['route' => 'zz.nowhere']);

        $this->post(route('noerd.apps.open', ['app' => 'ZZOPENED']))->assertNotFound();
    });
});

it('leads a person without a tenant to a page that says so', function (): void {
    $this->actingAs(NoerdUser::factory()->create());

    $this->get(route('noerd.apps'))->assertRedirect(route('noerd.no-tenant'));
    $this->get(route('noerd.no-tenant'))->assertOk()->assertInertia(fn(AssertableInertia $page) => $page
        ->component('noerd/NoTenant')
        ->where('logoutUrl', route('noerd.logout', absolute: false)));
});

describe('the quick menu', function (): void {
    beforeEach(function (): void {
        $this->actingAs(createNoerdUserForApp('ZZQUICK'));
        $shellRegistry = app(ShellRegistry::class);
        $shellRegistry->quickMenu('zz.entry', fn(): array => ['n' => 1]);
        $shellRegistry->quickMenu('zz.empty', fn(): ?array => null);
        $shellRegistry->quickMenu('zz.broken', fn(): array => throw new RuntimeException('zz'));
        $shellRegistry->quickMenu('zz.elsewhere', fn(): array => ['n' => 2], ['ZZELSE']);
        $this->shown = function (array $buttons): array {
            File::put(appConfigsPath('quick-menu.yml'), Yaml::dump(['buttons' => $buttons], 6));
            StaticConfigHelper::flushRuntimeCaches();

            return array_column($this->get(route('noerd.apps'))->assertOk()->inertiaProps('shell.quickMenu'), 'key');
        };
    });

    afterEach(fn() => File::delete(appConfigsPath('quick-menu.yml')));

    it('shows the entries its YAML names in that order and leaves out what has nothing to show', function (): void {
        app(ShellRegistry::class)->quickMenu('zz.other', fn(): array => ['n' => 3]);
        $keys = ['zz.unknown', 'zz.other', 'zz.empty', 'zz.broken', 'zz.elsewhere', 'zz.entry'];

        expect(($this->shown)(array_map(fn(string $key): array => ['key' => $key], $keys)))->toBe(['zz.other', 'zz.entry']);
    });

    it('shows an entry of an app only while the person may use one of them', function (array $rule, bool $shown): void {
        expect(($this->shown)([['key' => 'zz.entry', ...$rule]]))->toBe($shown ? ['zz.entry'] : []);
    })->with([
        'app in use' => [['apps' => ['ZZQUICK']], true],
        'another app' => [['apps' => ['ZZELSE']], false],
        'one of the apps' => [['apps' => ['ZZELSE', 'ZZQUICK']], true],
        'none of the apps' => [['apps' => ['ZZELSE', 'ZZMORE']], false],
    ]);

    it('shows an entry only to whoever has the ability it names', function (bool $allowed): void {
        Gate::define('zz-quick', fn(): bool => $allowed);

        expect(($this->shown)([['key' => 'zz.entry', 'policy' => 'zz-quick']]))->toBe($allowed ? ['zz.entry'] : []);
    })->with(['allowed' => true, 'refused' => false]);
});

describe('the navigation', function (): void {
    beforeEach(function (): void {
        $this->actingAs(createNoerdUserForApp('ZZNAV', profile: Profile::Admin));
        Route::middleware(['web', 'noerd'])->get('zz-nav', fn() => Inertia::render('noerd/Apps', ['apps' => []]))->name('zz.nav');
        Route::get('zz-nav-new', fn(): string => 'ok')->name('zz.nav.new');
        Route::getRoutes()->refreshNameLookups();
        $this->navigation = function (array $blocks): array {
            File::ensureDirectoryExists(appConfigsPath('zznav'));
            File::put(appConfigsPath('zznav/navigation.yml'), Yaml::dump(['blocks' => $blocks], 8));
            StaticConfigHelper::flushRuntimeCaches();
            TenantHelper::setSelectedApp('ZZNAV');
            app()->forgetScopedInstances();

            return $this->get('/zz-nav')->assertOk()->inertiaProps('shell.navigation');
        };
    });

    afterEach(fn() => File::deleteDirectory(appConfigsPath('zznav')));

    it('draws a block as its YAML says and marks the page that is open', function (): void {
        $navigation = ($this->navigation)([
            ['title' => 'Zz Plain', 'entries' => [['title' => 'Zz Here', 'route' => 'zz.nav', 'icon' => 'cpu', 'newRoute' => 'zz.nav.new'], ['title' => 'Zz Docs', 'url' => 'https://example.test', 'in' => 'tab']]],
            ['title' => 'Zz Buttons', 'displayMode' => 'buttons', 'icon' => 'star', 'entries' => [['title' => 'Zz New', 'route' => 'zz.nav.new']]],
        ]);

        expect($navigation['openSubmenu'])->toBeNull()
            ->and($navigation['blocks'][0])->toMatchArray(['title' => 'Zz Plain', 'style' => 'list', 'isSubmenu' => false])
            ->and($navigation['blocks'][0]['entries'][0])->toMatchArray(['title' => 'Zz Here', 'icon' => 'cpu', 'isActive' => true, 'external' => false])
            ->and($navigation['blocks'][0]['entries'][0]['link']['url'])->toBe('/zz-nav')
            ->and($navigation['blocks'][0]['entries'][0]['create']['url'])->toBe('/zz-nav-new')
            ->and($navigation['blocks'][0]['entries'][1])->toMatchArray(['isActive' => false, 'external' => true, 'create' => null])
            ->and($navigation['blocks'][1])->toMatchArray(['style' => 'buttons', 'icon' => 'star']);
    });

    it('folds a block away for the person who did', function (): void {
        $blocks = [['title' => 'Zz One', 'entries' => [['title' => 'A', 'route' => 'zz.nav']]], ['title' => 'Zz Two', 'entries' => [['title' => 'B', 'route' => 'zz.nav']]]];
        expect(array_column(($this->navigation)($blocks)['blocks'], 'expanded'))->toBe([true, true]);

        $this->postJson(route('noerd.shell.state'), ['block' => ['title' => 'Zz Two', 'visible' => false]])->assertNoContent();

        expect(array_column(($this->navigation)($blocks)['blocks'], 'expanded'))->toBe([true, false]);
    });

    it('keeps an entry of a super admin from everybody else and marks an address of its own', function (): void {
        $entries = [['title' => 'Zz Open', 'url' => '/zz-nav'], ['title' => 'Zz Super', 'route' => 'zz.nav.new', 'access' => 'superAdmin']];
        $shown = fn(): array => ($this->navigation)([['title' => 'Zz', 'entries' => $entries]])['blocks'][0]['entries'];

        expect(array_column($shown(), 'title'))->toBe(['Zz Open'])
            ->and($shown()[0]['isActive'])->toBeTrue();

        NoerdAuth::user()->forceFill(['super_admin' => true])->save();
        expect(array_column($shown(), 'title'))->toBe(['Zz Open', 'Zz Super']);
    });

    it('hands the arguments of an entry to its "+" and counts behind its title', function (): void {
        $entry = ($this->navigation)([['title' => 'Zz', 'entries' => [[
            'title' => 'Zz Here', 'route' => 'zz.nav', 'newRoute' => 'zz.nav.new', 'arguments' => ['kind' => 'a'],
            'count' => ['resource' => 'noerd_language'],
        ]]]])['blocks'][0]['entries'][0];

        expect($entry['create']['url'])->toBe('/zz-nav-new?kind=a')
            ->and($entry['count'])->toBe((string) NoerdLanguage::query()->count())->not->toBe('0');
    });

    it('opens the submenu that holds the page', function (): void {
        $navigation = ($this->navigation)([
            ['title' => 'Zz Other', 'submenu' => true, 'entries' => [['title' => 'Zz New', 'route' => 'zz.nav.new']]],
            ['title' => 'Zz Open', 'submenu' => true, 'entries' => [['title' => 'Zz Here', 'route' => 'zz.nav']]],
        ]);

        expect(array_column($navigation['blocks'], 'isSubmenu'))->toBe([true, true])
            ->and($navigation['openSubmenu'])->toBe('1');
    });

    it('offers the "+" of an entry only to whoever may create its records', function (): void {
        $entry = fn(): array => ($this->navigation)([['title' => 'Zz', 'entries' => [
            ['title' => 'Zz Languages', 'route' => 'noerd.languages.index', 'newRoute' => 'noerd.languages.create'],
        ]]])['blocks'][0]['entries'][0];

        expect($entry()['create']['url'])->toBe(route('noerd.languages.create', absolute: false));

        allowOnlyReading();

        expect($entry()['create'])->toBeNull()
            ->and($entry()['link']['url'])->toBe(route('noerd.languages.index', absolute: false));
    });

    it('shows only the entries of a source its block names, in that order', function (): void {
        app(DynamicNavigationRegistryService::class)->register(new class implements DynamicNavigationProviderContract {
            public function type(): string
            {
                return 'zz-dynamic';
            }

            public function items(): array
            {
                return array_map(fn(string $key): array => ['key' => $key, 'title' => $key, 'url' => '/' . $key], ['zz-a', 'zz-b', 'zz-c']);
            }
        });

        $blocks = ($this->navigation)([['title' => 'Zz Data', 'source' => 'zz-dynamic', 'only' => ['zz-c', 'zz-unknown', 'zz-a']]])['blocks'];

        expect(array_column($blocks[0]['entries'], 'title'))->toBe(['zz-c', 'zz-a']);
    });

    it('shows an entry about tenants once there are several, whatever the switch says', function (): void {
        config(['noerd.tenants.enabled' => false]);
        $titles = fn(): array => array_column(($this->navigation)([['title' => 'Zz', 'entries' => [
            ['title' => 'Zz Here', 'route' => 'zz.nav'],
            ['title' => 'Zz Tenants', 'route' => 'zz.nav.new', 'showIfFeature' => 'multipleTenants'],
        ]]])['blocks'][0]['entries'], 'title');

        expect($titles())->toBe(['Zz Here']);

        NoerdTenant::factory()->create();

        expect($titles())->toBe(['Zz Here', 'Zz Tenants']);
    });
});

it('shows the top bar entries modules register in their order and leaves out what has nothing to show', function (): void {
    $shellRegistry = app(ShellRegistry::class);
    $shellRegistry->topBar('zz.second', fn(): array => ['n' => 2], sort: 200);
    $shellRegistry->topBar('zz.first', fn(): array => ['n' => 1], sort: 10);
    $shellRegistry->topBar('zz.nothing', fn(): ?array => null);
    $shellRegistry->topBar('zz.broken', fn(): array => throw new RuntimeException('zz'));
    $shellRegistry->topBar('zz.of-app', fn(): array => ['n' => 3], ['ZZ-NO-SUCH-APP']);

    $this->actingAs(NoerdUser::factory()->withExampleTenant()->create())
        ->get(route('noerd.apps'))
        ->assertInertia(fn(AssertableInertia $page) => $page->where('shell.topBar', [
            ['key' => 'zz.first', 'props' => ['n' => 1]],
            ['key' => 'zz.second', 'props' => ['n' => 2]],
        ]));
});

it('sends a frame the page without the shell', function (): void {
    $this->actingAs(NoerdUser::factory()->withExampleTenant()->create());
    $version = $this->get(route('noerd.apps'))->viewData('page')['version'];
    // Both requests of this test share one application, and with it what the first one shared.
    Inertia::flushShared();

    $this->get(route('noerd.apps'), ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) $version, 'X-Noerd-Frame' => 'modal'])
        ->assertOk()
        ->assertJsonPath('component', 'noerd/Apps')
        ->assertJsonMissingPath('props.shell')
        ->assertJsonMissingPath('props.translations');
});

it('names the environment everywhere but in production', function (string $environment, ?string $label): void {
    $this->app['env'] = $environment;
    // The rollback after the test asks a question in production.
    $this->beforeApplicationDestroyed(fn() => $this->app['env'] = 'testing');

    $banner = $this->actingAs(NoerdUser::factory()->withExampleTenant()->create())->get(route('noerd.profile'))->assertOk()->inertiaProps('shell.banners.environment');

    expect($banner['label'] ?? null)->toBe($label);
})->with([['staging', 'Staging'], ['production', null]]);

it('names the language of the person and the favicon of the installation in the document', function (): void {
    $user = NoerdUser::factory()->withExampleTenant()->create();
    addTenantLanguage((int) $user->selected_tenant_id);
    $user->locale = 'de';
    $this->actingAs($user);

    config(['noerd.appearance.favicon' => '/zz-icon.svg']);
    $this->get(route('noerd.apps'))->assertOk()->assertSee('<html lang="de"', false)->assertSee('<link rel="icon" href="/zz-icon.svg"', false);

    config(['noerd.appearance.favicon' => null]);
    $this->get(route('noerd.apps'))->assertOk()->assertDontSee('rel="icon"', false);
});

it('preloads the fonts unless a page brings its own', function (): void {
    Route::middleware('web')->get('zz-fonts', fn() => Inertia::render('noerd/Apps')->withViewData('preloadFonts', false));

    $this->get(route('noerd.login'))->assertOk()->assertSee('as="font"', false);
    $this->get('/zz-fonts')->assertOk()->assertDontSee('as="font"', false)->assertSee('vendor/noerd/fonts/fonts.css', false);
});
