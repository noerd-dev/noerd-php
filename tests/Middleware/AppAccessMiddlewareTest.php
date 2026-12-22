<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Noerd\Exceptions\NoerdException;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\TenantHelper;
use Noerd\Middleware\AppAccessMiddleware;
use Noerd\Models\NoerdUser;
use Noerd\Tests\TestCase;
use Symfony\Component\Yaml\Yaml;

uses(TestCase::class, RefreshDatabase::class);

function zzAttachApp(string $name, bool $hidden = false): void
{
    TenantHelper::getSelectedTenant()->assignApp(ensureTenantApp($name), ['is_hidden' => $hidden]);
}

/**
 * @param  list<string>  $apps
 */
function zzRunAppAccess(array $apps, ?string $route = null, bool $frame = false): string
{
    $request = Request::create('/zz', server: $frame ? ['HTTP_X_NOERD_FRAME' => 'modal'] : []);
    $request->setRouteResolver(fn() => $route === null ? null : Route::getRoutes()->getByName($route));

    return (string) (new AppAccessMiddleware())->handle($request, fn() => response('OK'), ...$apps)->getContent();
}

beforeEach(function (): void {
    $this->actingAs(NoerdUser::factory()->withExampleTenant()->create());
});

afterEach(function (): void {
    File::deleteDirectory(appConfigsPath('zzshop'));
    File::deleteDirectory(appConfigsPath('zzcatalog'));
});

it('sends a guest to the login and a person without a tenant to the notice', function (): void {
    Route::middleware(['web', 'noerd.app:zzshop'])->get('zz-shop', fn(): string => 'shop');
    TenantHelper::setSelectedTenantId(null);

    $this->get('zz-shop')->assertRedirect(route('noerd.no-tenant'));

    auth('noerd')->logout();

    $this->get('zz-shop')->assertRedirect(route('noerd.login'));
});

describe('the selected app', function (): void {
    it('becomes the visible app of the route', function (): void {
        zzAttachApp('ZZSHOP');
        zzAttachApp('ZZOTHER');
        TenantHelper::setSelectedApp('ZZOTHER');

        expect(zzRunAppAccess(['zzshop']))->toBe('OK')
            ->and(TenantHelper::getSelectedApp())->toBe('ZZSHOP');
    });

    it('stays for a page loaded into a frame above it', function (): void {
        zzAttachApp('ZZSHOP');
        zzAttachApp('ZZOTHER');
        TenantHelper::setSelectedApp('ZZOTHER');

        expect(zzRunAppAccess(['zzshop'], frame: true))->toBe('OK')
            ->and(TenantHelper::getSelectedApp())->toBe('ZZOTHER');
    });

    it('stays on the route of a hidden app', function (): void {
        zzAttachApp('ZZSHOP');
        zzAttachApp('ZZCATALOG', hidden: true);
        TenantHelper::setSelectedApp('ZZSHOP');

        expect(zzRunAppAccess(['zzcatalog']))->toBe('OK')
            ->and(TenantHelper::getSelectedApp())->toBe('ZZSHOP');
    });

    it('becomes the hidden app while no usable app is selected', function (?string $selected): void {
        zzAttachApp('ZZDENIED');
        zzAttachApp('ZZCATALOG', hidden: true);
        Gate::define(AccessHelper::APP_GATE, fn(?NoerdUser $user, string $app): bool => $app !== 'ZZDENIED');
        TenantHelper::setSelectedApp($selected);

        zzRunAppAccess(['zzcatalog']);

        expect(TenantHelper::getSelectedApp())->toBe('ZZCATALOG');
    })->with([
        'none' => [null],
        'one the tenant does not have' => ['ZZUNASSIGNED'],
        'one the gate denies' => ['ZZDENIED'],
    ]);

    it('stays when it is one of the apps of the route, whatever their order', function (): void {
        zzAttachApp('ZZBASE', hidden: true);
        zzAttachApp('ZZPLUS');
        TenantHelper::setSelectedApp('ZZPLUS');

        zzRunAppAccess(['zzbase', 'zzplus']);

        expect(TenantHelper::getSelectedApp())->toBe('ZZPLUS');
    });

    it('becomes a visible app of the route before a hidden one', function (): void {
        zzAttachApp('ZZBASE', hidden: true);
        zzAttachApp('ZZPLUS');
        TenantHelper::setSelectedApp(null);

        zzRunAppAccess(['zzbase', 'zzplus']);

        expect(TenantHelper::getSelectedApp())->toBe('ZZPLUS');
    });

    it('becomes the app whose navigation links the page of a hidden app', function (string $linking): void {
        zzAttachApp('ZZINFO');
        zzAttachApp('ZZSHOP');
        zzAttachApp('ZZCATALOG', hidden: true);
        File::ensureDirectoryExists(appConfigsPath($linking));
        File::put(appConfigsPath("{$linking}/navigation.yml"), Yaml::dump(['blocks' => [['title' => 'Zz', 'entries' => [
            ['title' => 'Chats', 'route' => 'zz.inbox', 'arguments' => ['type' => 'employee']],
        ]]]], 8));
        Route::get('zz-inbox', fn(): string => 'inbox')->name('zz.inbox');
        Route::getRoutes()->refreshNameLookups();
        TenantHelper::setSelectedApp('ZZINFO');

        zzRunAppAccess(['zzcatalog'], 'zz.inbox');

        expect(TenantHelper::getSelectedApp())->toBe(mb_strtoupper($linking));
    })->with(['a visible app' => 'zzshop', 'the hidden app itself' => 'zzcatalog']);
});

describe('a route of several apps', function (): void {
    beforeEach(function (): void {
        zzAttachApp('ZZBASE');
        zzAttachApp('ZZPLUS');
    });

    it('opens through the one app the person may use', function (?string $selected): void {
        Gate::define(AccessHelper::APP_GATE, fn(?NoerdUser $user, string $app): bool => $app === 'ZZPLUS');
        TenantHelper::setSelectedApp($selected);

        expect(zzRunAppAccess(['zzbase', 'zzplus']))->toBe('OK')
            ->and(TenantHelper::getSelectedApp())->toBe('ZZPLUS');
    })->with(['no app selected' => [null], 'the denied app selected' => ['ZZBASE']]);

    it('is closed when the person may use none of them', function (): void {
        Gate::define(AccessHelper::APP_GATE, fn(): bool => false);

        zzRunAppAccess(['zzbase', 'zzplus']);
    })->throws(NoerdException::class, 'ZZBASE');
});
