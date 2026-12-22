<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Inertia\Inertia;
use Noerd\Dashboard\Dashboard;
use Noerd\Dashboard\DashboardCard;
use Noerd\Dashboard\DashboardSection;
use Noerd\Data\Screen;
use Noerd\Enums\Profile;
use Noerd\Enums\ScreenKind;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Http\Controllers\DashboardController;
use Noerd\Models\NoerdCollection;
use Noerd\Models\NoerdCollectionEntry;
use Noerd\Models\NoerdLanguage;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Tests\Support\SetupScreenLayouts;
use Noerd\Tests\Support\StandaloneDialog\Dialogs\WelcomeZzGuest;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, SetupScreenLayouts::class);

final class ZzPageContractDashboard extends Dashboard
{
    protected ?string $yaml = 'zzcontract::zz-contract-dashboard';

    public function sections(Request $request): array
    {
        return [
            DashboardSection::make('Languages', [
                DashboardCard::make('Languages')->icon('languages')->route('noerd.languages.index')->value(fn(): int => 2),
            ]),
        ];
    }
}

function zzPageContractDirectory(): string
{
    return (string) (getenv('NOERD_CONTRACT_DIR') ?: dirname(__DIR__, 3) . '/noerd-react/testing/contract');
}

function zzPageContractExports(): bool
{
    return getenv('NOERD_CONTRACT') === 'export';
}

/**
 * The page object of a response, its translations cut down to one.
 *
 * @return array{component: string, url: string, props: array<string, mixed>}
 */
function zzPageContractPage(TestResponse $response, int $status): array
{
    $response->assertStatus($status);
    $page = $response->viewData('page');
    $props = $page['props'];

    if (isset($props['translations'])) {
        $props['translations'] = ['Save' => 'Save'];
    }

    return ['component' => $page['component'], 'url' => $page['url'], 'props' => $props];
}

function zzPageContractShape(mixed $value): mixed
{
    if (! is_array($value)) {
        return is_int($value) || is_float($value) ? 'number' : get_debug_type($value);
    }

    // A map by id counts as a list: the ids differ from database to database.
    if (array_filter(array_keys($value), is_string(...)) !== []) {
        return array_map(zzPageContractShape(...), $value);
    }

    $kinds = array_map(zzPageContractShape(...), array_values($value));
    $distinct = array_values(array_unique(array_map(fn(mixed $kind): string => (string) json_encode($kind), $kinds)));
    sort($distinct);

    return ['list of' => $distinct];
}

/** Hold the page against its fixture; `NOERD_CONTRACT=export vendor/bin/pest tests/Contract` writes the fixtures anew. */
function zzPageContract(TestResponse $response, ?string $variant = null, int $status = 200): void
{
    $page = zzPageContractPage($response, $status);
    $file = zzPageContractDirectory() . '/' . $page['component'] . ($variant !== null ? "@{$variant}" : '') . '.json';

    if (zzPageContractExports()) {
        File::ensureDirectoryExists(dirname($file));
        File::put($file, json_encode($page, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");

        return;
    }

    expect(is_file($file))->toBeTrue("The contract has no fixture {$file}: export it with NOERD_CONTRACT=export.");

    $fixture = json_decode((string) file_get_contents($file), true);

    expect(zzPageContractShape(json_decode((string) json_encode($page['props']), true)))->toEqual(zzPageContractShape($fixture['props']), "{$page['component']} does not answer the shape of its fixture: export it with NOERD_CONTRACT=export.")
        ->and($page['component'])->toBe($fixture['component']);
}

/**
 * A GET as its own request: Inertia keeps what an earlier request of the test shared.
 *
 * @param  array<string, string>  $headers
 */
function zzPageContractGet(string $uri, array $headers = []): TestResponse
{
    Inertia::flushShared();

    return test()->get($uri, $headers);
}

function zzPageContractAdmin(): NoerdUser
{
    $user = NoerdUser::factory()->adminUser()->create(['name' => 'Ada Admin', 'email' => 'ada@example.com']);
    $user->forceFill(['super_admin' => true])->save();
    $tenant = NoerdTenant::query()->findOrFail($user->selected_tenant_id);
    $tenant->forceFill(['name' => 'Contract Tenant'])->save();
    $tenant->assignApp(ensureTenantApp('ZZCONTRACT', ['title' => 'Zz Contract']));
    config(['noerd.tenants.enabled' => true]);
    test()->actingAs($user, NoerdAuth::GUARD);

    return $user;
}

beforeEach(function (): void {
    if (! zzPageContractExports() && ! is_dir(zzPageContractDirectory())) {
        $this->markTestSkipped('The contract fixtures of @noerd/react are not checked out next to this package.');
    }

    $this->travelTo('2026-01-15 10:00:00');
    fake()->seed(20260115);

    $this->fakeUserScreens();
    $this->writeLanguageScreens();
    $this->writeTenantScreens();
    $this->writeSettingsScreen();
    $this->collectionPath = $this->writePlacesCollection();
});

afterEach(function (): void {
    File::delete($this->collectionPath ?? []);
    File::deleteDirectory(appConfigsPath('zzcontract'));
    File::deleteDirectory(appConfigsPath('zzscreen'));
    StaticConfigHelper::flushRuntimeCaches();
});

it('answers the pages of a guest', function (): void {
    zzPageContract(zzPageContractGet('/noerd/login'));
    zzPageContract(zzPageContractGet('/noerd/forgot-password'));
    zzPageContract(zzPageContractGet('/noerd/reset-password/contract-token?email=ada%40example.com'));
});

it('answers the page of a person without a tenant', function (): void {
    $this->actingAs(NoerdUser::factory()->create(['name' => 'Nobody', 'email' => 'nobody@example.com']), NoerdAuth::GUARD);

    zzPageContract(zzPageContractGet('/noerd/no-tenant'));
});

it('answers the apps and the profile', function (): void {
    zzPageContractAdmin();

    zzPageContract(zzPageContractGet('/noerd/apps'));
    zzPageContract(zzPageContractGet('/noerd/profile'));
    zzPageContract(zzPageContractGet('/noerd/profile/language'));
    zzPageContract(zzPageContractGet('/noerd/profile/tenants'));
    zzPageContract(zzPageContractGet('/noerd/profile/delete-account'));
});

it('answers a dashboard and the error page', function (): void {
    zzPageContractAdmin();
    writeScreenYaml('zzcontract::zz-contract-dashboard', ['title' => 'Zz Overview', 'access' => 'members', 'channels' => ['screen']], 'dashboard');

    Route::middleware('noerd')->get('noerd/zz-contract-dashboard', DashboardController::class)
        ->metadata((new Screen(ScreenKind::Dashboard, 'noerd/Dashboard', ZzPageContractDashboard::class))->toMetadata('zz-contract'))
        ->name('zz-contract');
    Route::getRoutes()->refreshNameLookups();

    zzPageContract(zzPageContractGet('/noerd/zz-contract-dashboard'));
    zzPageContract(zzPageContractGet('/noerd/setup/users/999999/edit'), status: 404);
});

it('answers the setup pages', function (): void {
    $user = zzPageContractAdmin();
    $tenantId = (int) $user->selected_tenant_id;
    $other = NoerdUser::factory()->create(['name' => 'Bob User', 'email' => 'bob@example.com', 'selected_tenant_id' => $tenantId]);
    NoerdTenant::query()->findOrFail($tenantId)->addMember($other, Profile::User->value);

    zzPageContract(zzPageContractGet('/noerd/setup/users'));
    zzPageContract(zzPageContractGet('/noerd/setup/users/create'), 'create');
    zzPageContract(zzPageContractGet("/noerd/setup/users/{$other->id}/edit"));
    zzPageContract(zzPageContractGet("/noerd/setup/users/{$other->id}/password"));
    zzPageContract(zzPageContractGet("/noerd/setup/users/{$other->id}/delete-account"));

    zzPageContract(zzPageContractGet('/noerd/setup/tenants'));
    zzPageContract(zzPageContractGet("/noerd/setup/tenants/{$tenantId}/edit"));
    zzPageContract(zzPageContractGet('/noerd/setup/tenant-apps'));
    zzPageContract(zzPageContractGet('/noerd/setup/system-settings'));

    $language = inTenant($tenantId, fn(): NoerdLanguage => NoerdLanguage::factory()->create(['tenant_id' => $tenantId, 'code' => 'fr', 'name' => 'French']));
    zzPageContract(zzPageContractGet('/noerd/setup/languages'));
    zzPageContract(zzPageContractGet('/noerd/setup/languages/create'), 'create');
    zzPageContract(zzPageContractGet("/noerd/setup/languages/{$language->id}/edit"));

    $entry = inTenant($tenantId, function (): NoerdCollectionEntry {
        $collection = NoerdCollection::query()->firstOrCreate(['collection_key' => 'ZZ-PLACES'], ['name' => 'Zz Places']);
        $entry = new NoerdCollectionEntry();
        $entry->forceFill(['collection_id' => $collection->id, 'data' => ['name' => ['en' => 'Germany'], 'code' => 'DE'], 'sort_order' => 1])->save();

        return $entry;
    });
    zzPageContract(zzPageContractGet('/noerd/setup/collections?collection=zz-places'));
    zzPageContract(zzPageContractGet('/noerd/setup/collections/create?collection=zz-places'), 'create');
    zzPageContract(zzPageContractGet("/noerd/setup/collections/{$entry->id}/edit?collection=zz-places"));
});

it('answers the form of a dialog', function (): void {
    actingAsNoerdUserForApp('ZZSCREEN');
    writeScreenYaml('zzscreen::zz-screen-items-list', ['columns' => [['field' => 'title', 'label' => 'Title']]]);
    writeScreenYaml('zzscreen::zz-screen-item-detail', ['fields' => [['field' => 'title', 'type' => 'text']]], 'detail');
    writeScreenYaml('zzscreen::welcome-zz-guest-dialog', ['title' => 'Welcome', 'fields' => [['field' => 'name', 'label' => 'Guest name', 'type' => 'text', 'required' => true]]], 'dialog');
    StaticConfigHelper::flushRuntimeCaches();
    app(ResourceDirectory::class)->addNamespace('Noerd\\Tests\\Support\\ScreenOnly\\Resources');
    app(ResourceDirectory::class)->addNamespace('Noerd\\Tests\\Support\\StandaloneDialog\\Resources');

    Route::middleware(['web', 'noerd'])->group(fn() => Route::noerd('zz-welcome', WelcomeZzGuest::class)->name('zz.welcome'));
    Route::getRoutes()->refreshNameLookups();

    zzPageContract(zzPageContractGet(route('zz.welcome', ['name' => 'Ada'], absolute: false)));
});
