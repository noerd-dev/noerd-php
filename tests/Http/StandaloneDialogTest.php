<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Lint\StepLinter;
use Noerd\Models\NoerdApp;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Resources\DialogGateway;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceRefusedException;
use Noerd\Services\ChannelCatalogService;
use Noerd\Services\ScreenResolverService;
use Noerd\Tests\Support\ScreenOnly\Dialogs\ImportZzItems;
use Noerd\Tests\Support\ScreenOnly\ZzScreenItem;
use Noerd\Tests\Support\StandaloneDialog\Dialogs\SayZzGoodbye;
use Noerd\Tests\Support\StandaloneDialog\Dialogs\WelcomeZzGuest;
use Noerd\Tests\Support\UsesScreenItems;
use Noerd\Tests\TestCase;
use Symfony\Component\Yaml\Yaml;

uses(TestCase::class, RefreshDatabase::class, UsesScreenItems::class);

/**
 * @param  array<string, mixed>  $access
 * @param  list<string>  $channels
 */
function zzWelcomeYaml(array $access = ['apps' => ['ZZSCREEN']], array $channels = ['screen', 'mcp']): void
{
    File::put(writeScreenYaml('zzscreen::welcome-zz-guest-dialog', viewType: 'dialog'), Yaml::dump([...$access, 'channels' => $channels, 'title' => 'Welcome', 'saveLabel' => 'Greet', 'fields' => [
        ['field' => 'name', 'label' => 'Guest name', 'type' => 'text', 'required' => true],
        ['field' => 'next', 'type' => 'text'],
    ]], 8));
    StaticConfigHelper::flushRuntimeCaches();
}

function zzStandaloneContext(string $channel = ResourceContext::MCP): ResourceContext
{
    return new ResourceContext((int) test()->user->selected_tenant_id, $channel, user: NoerdAuth::user());
}

beforeEach(function (): void {
    $this->user = actingAsNoerdUserForApp('ZZSCREEN');
    $this->writeItemScreens(['actions' => [
        ['label' => 'Hand over', 'dialog' => 'hand_over_zz_items'],
        ['label' => 'Import', 'dialog' => 'import_zz_items'],
    ]]);
    foreach (['hand-over-zz-items-dialog' => 'name', 'import-zz-items-dialog' => 'title', 'say-zz-goodbye-dialog' => 'name'] as $name => $field) {
        writeScreenYaml("zzscreen::{$name}", ['channels' => ['screen', 'mcp'], 'fields' => [['field' => $field, 'type' => 'text']]], 'dialog');
    }
    zzWelcomeYaml();

    app(ResourceDirectory::class)->addNamespace('Noerd\\Tests\\Support\\StandaloneDialog\\Resources');
    Route::middleware('noerd')->group(function (): void {
        Route::noerd('zz-welcome', WelcomeZzGuest::class)->name('zz.welcome');
        Route::noerd('zz-goodbye', SayZzGoodbye::class)->name('zz.goodbye');
    });
    $this->routeItems();
    $this->dialogGateway = app(DialogGateway::class);
});

afterEach(function (): void {
    WelcomeZzGuest::$unavailable = null;
});

describe('its page', function (): void {
    it('shows its form on its own route, started with the arguments it was opened with', function (): void {
        $this->get(route('zz.welcome', ['name' => 'Ada']))
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->component('noerd/Dialog')
                ->where('detail.page.saveLabel', 'Greet')
                ->where('detail.record.name', 'Ada'));
    });

    it('sends a form that starts empty as a map of values, never as a list', function (): void {
        $page = $this->get(route('zz.items.type-dialog', ['dialog' => 'hand_over_zz_items']), ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest'])->assertOk()->getContent();

        expect(json_decode($page, false)->props->detail->record)->toBeObject()->toEqual((object) []);
    });

    it('runs in a frame, writes through the resource it names and closes with its message', function (): void {
        $this->post(route('zz.welcome.store'), ['record' => ['name' => 'Bob']], TestCase::FRAME_WRITE)
            ->assertOk()
            ->assertJson(['flash' => ['message' => 'Welcome Bob.'], 'close' => true]);

        expect(ZzScreenItem::query()->sole()->title)->toBe('Bob');
    });

    it('leads on to the start page of the app once it ran as a page', function (): void {
        Route::middleware('noerd')->get('zz-start', fn(): string => 'start')->name('zz.start');
        Route::getRoutes()->refreshNameLookups();
        NoerdApp::query()->where('name', 'ZZSCREEN')->update(['route' => 'zz.start']);
        $page = route('zz.welcome');

        expect($this->get($page)->assertOk()->inertiaProps('leave'))->toBe('/zz-start');
        $this->from($page)->post(route('zz.welcome.store'), ['record' => ['name' => 'Bob']])->assertRedirect('/zz-start');
        expect(ZzScreenItem::query()->sole()->title)->toBe('Bob');
    });

    it('validates its input against its YAML and names the field by its label', function (): void {
        $this->post(route('zz.welcome.store'), ['record' => ['name' => '']], TestCase::FRAME_WRITE)
            ->assertUnprocessable()
            ->assertJsonPath('errors.name.0', __('validation.required', ['attribute' => 'Guest name']));

        expect(ZzScreenItem::query()->exists())->toBeFalse();
    });

    it('hands rich text on without markup that runs', function (): void {
        writeScreenYaml('zzscreen::welcome-zz-guest-dialog', ['fields' => [['field' => 'name', 'type' => 'richText']]], 'dialog');
        StaticConfigHelper::flushRuntimeCaches();

        $this->post(route('zz.welcome.store'), ['record' => ['name' => '<p onclick="x()">Bob</p><script>x()</script>']], TestCase::FRAME_WRITE)->assertOk();

        expect(ZzScreenItem::query()->sole()->title)->toBe('<p>Bob</p>');
    });
});

describe('who may run it', function (): void {
    it('is open to nobody else than its YAML names', function (array $access): void {
        zzWelcomeYaml($access);

        $this->get(route('zz.welcome'))->assertForbidden();
        expect($this->dialogGateway->offers('welcome_zz_guest', zzStandaloneContext()))->toBeFalse()
            ->and(fn() => $this->dialogGateway->act('welcome_zz_guest', zzStandaloneContext(), ['name' => 'X']))->toThrow(AuthorizationException::class);
    })->with([
        'neither apps nor access' => [[]],
        'an app the person may not use' => [['apps' => ['ZZOTHER']]],
    ]);

    it('exists only on the channels its YAML names', function (): void {
        zzWelcomeYaml(channels: ['mcp']);

        $this->get(route('zz.welcome'))->assertNotFound();
        expect($this->dialogGateway->offers('welcome_zz_guest', zzStandaloneContext()))->toBeTrue()
            ->and($this->dialogGateway->offers('welcome_zz_guest', zzStandaloneContext(ResourceContext::SCREEN)))->toBeFalse();
    });

    it('needs the named action it requires', function (): void {
        Gate::define(AccessHelper::ACTION_GATE, fn(mixed $user, string $key): bool => $key !== 'zz_goodbye');

        $this->get(route('zz.goodbye'))->assertForbidden();
        expect(fn() => $this->dialogGateway->act('say_zz_goodbye', zzStandaloneContext(), ['name' => 'X']))->toThrow(AuthorizationException::class);
    });

    it('shows why it cannot run in place of the save, and refuses to run', function (): void {
        WelcomeZzGuest::$unavailable = 'Closed today.';

        $this->get(route('zz.welcome'))->assertOk()->assertInertia(fn(AssertableInertia $page) => $page->where('detail.page.canSave', false));
        expect(fn() => $this->dialogGateway->act('welcome_zz_guest', zzStandaloneContext(), ['name' => 'X']))->toThrow(ResourceRefusedException::class, 'Closed today.');
    });

    it('writes only what the resources let the person write', function (): void {
        allowOnlyReading();

        expect(fn() => $this->dialogGateway->act('welcome_zz_guest', zzStandaloneContext(), ['name' => 'Read only']))->toThrow(AuthorizationException::class)
            ->and(ZzScreenItem::query()->exists())->toBeFalse();
    });

    it('takes back what it wrote when it fails', function (): void {
        expect(fn() => $this->dialogGateway->act('welcome_zz_guest', zzStandaloneContext(), ['name' => 'Rolled', 'next' => 'fail']))->toThrow(RuntimeException::class)
            ->and(ZzScreenItem::query()->exists())->toBeFalse();
    });
});

describe('the dialog that follows', function (): void {
    it('is another dialog without a resource, the answer shown above its form', function (): void {
        $goodbye = route('zz.goodbye', ['name' => 'Bob'], absolute: false);

        $this->post(route('zz.welcome.store'), ['record' => ['name' => 'Bob', 'next' => 'goodbye']], TestCase::FRAME_WRITE)
            ->assertOk()
            ->assertJson(['redirect' => $goodbye, 'close' => false]);

        $this->get($goodbye)->assertOk()->assertInertia(fn(AssertableInertia $page) => $page
            ->where('previous.message', 'Welcome Bob.')
            ->where('detail.record.name', 'Bob'));
    });

    it('is named to a client only while the person may run it', function (): void {
        $then = fn(): ?array => $this->dialogGateway->act('welcome_zz_guest', zzStandaloneContext(), ['name' => 'Cy', 'next' => 'goodbye'])->then;

        expect($then())->toBe(['resource' => null, 'dialog' => 'say_zz_goodbye', 'id' => null, 'arguments' => ['name' => 'Cy']]);

        Gate::define(AccessHelper::ACTION_GATE, fn(mixed $user, string $key): bool => $key !== 'zz_goodbye');

        expect($then())->toBeNull();
    });

    it('may be a dialog of a resource, which may lead on to it in turn', function (): void {
        $this->post(route('zz.welcome.store'), ['record' => ['name' => 'Bob', 'next' => 'import']], TestCase::FRAME_WRITE)
            ->assertOk()
            ->assertJson(['redirect' => route('zz.items.type-dialog', ['title' => 'Bob', 'dialog' => 'import_zz_items'], absolute: false), 'close' => false]);

        $this->post(route('zz.items.type-dialog.store', ['dialog' => 'hand_over_zz_items']), ['record' => ['name' => 'Eve']], TestCase::FRAME_WRITE)
            ->assertOk()
            ->assertJson(['redirect' => route('zz.welcome', ['name' => 'Eve'], absolute: false), 'close' => false]);
    });
});

it('names its page in the channel catalog, and no REST call even where its YAML names the API', function (): void {
    zzWelcomeYaml(channels: ['screen', 'api']);

    $calls = collect(app(ChannelCatalogService::class)->calls($this->user, (int) $this->user->selected_tenant_id))->where('dialog', 'welcome_zz_guest');

    expect($calls->pluck('call', 'channel'))->toHaveKey(ResourceContext::SCREEN, 'zz.welcome')->not->toHaveKey(ResourceContext::API);
});

it('serves no dialog of a resource on a line of its own', function (): void {
    expect(fn() => app(ScreenResolverService::class)->ofClass(ImportZzItems::class))->toThrow(InvalidArgumentException::class, 'whose routes serve it');
});

it('refuses a dialog without a resource that asks for a record', function (): void {
    app(ResourceDirectory::class)->addNamespace('Noerd\\Tests\\Support\\StandaloneDialogBroken\\Resources');

    expect(fn() => app(ResourceDirectory::class)->standaloneDialogs())->toThrow(InvalidArgumentException::class, 'runs on no record');
});

it('lints a YAML without apps, the agent channel and an entry that names it as a dialog of a resource', function (): void {
    zzWelcomeYaml(access: [], channels: ['screen', 'agent']);
    $this->writeItemScreens(['actions' => [['label' => 'Welcome', 'dialog' => 'welcome_zz_guest']]]);

    $messages = array_column(app(StepLinter::class)->lint([appConfigsPath('zzscreen')]), 'message');

    expect(implode("\n", $messages))
        ->toContain('[welcome_zz_guest] has no $resource, so its YAML alone decides')
        ->toContain('no agent registration names it yet')
        ->toContain('`welcome_zz_guest` is a dialog without a resource');
});
