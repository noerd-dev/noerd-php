<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Noerd\Contracts\MediaResolverContract;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Http\ResourceRoutes;
use Noerd\Models\NoerdSettings;
use Noerd\Models\NoerdUser;
use Noerd\Services\NullMediaResolverService;
use Noerd\Settings\Settings;
use Noerd\Settings\SettingsRegistry;
use Noerd\Tests\TestCase;
use Noerd\Uploads\TemporaryUpload;

uses(TestCase::class, RefreshDatabase::class);

final class ZzPageSettings extends Settings
{
    protected ?string $yaml = 'zzsettings::zz-settings-page';

    public function model(): string
    {
        return NoerdSettings::class;
    }

    public function rules(): array
    {
        return ['currency' => ['size:3']];
    }

    public function layout(): array
    {
        return [
            'title' => 'Zz settings',
            'description' => 'How the tenant counts',
            'tabs' => [
                ['number' => 1, 'label' => 'Money'],
                ['number' => 2, 'label' => 'Region'],
            ],
            'fields' => [
                ['field' => 'currency', 'type' => 'text', 'required' => true],
                ['field' => 'locale', 'type' => 'text', 'readOnly' => true, 'tab' => 2],
            ],
        ];
    }
}

final class ZzImageSettings extends Settings
{
    protected ?string $yaml = 'zzsettings::zz-image-settings';

    public function model(): string
    {
        return NoerdSettings::class;
    }

    public function layout(): array
    {
        return ['title' => 'Zz image', 'fields' => [['field' => 'locale', 'type' => 'image']]];
    }
}

final class ZzSecretSettings extends Settings
{
    protected ?string $yaml = 'zzsettings::zz-secret-settings';

    public function model(): string
    {
        return NoerdSettings::class;
    }

    public function layout(): array
    {
        return ['title' => 'Zz', 'fields' => [
            ['field' => 'currency', 'type' => 'text', 'showIf' => 'default_language'],
            ['field' => 'locale', 'type' => 'password', 'required' => true],
        ]];
    }
}

/**
 * @param  class-string<Settings>  $settings
 */
function zzSettingsRoute(string $uri, string $settings): void
{
    writeScreenYaml((string) app($settings)->yaml(), viewType: 'settings');
    Route::middleware('noerd')->group(fn() => Route::noerd($uri, $settings));
    Route::getRoutes()->refreshNameLookups();
}

beforeEach(function (): void {
    zzSettingsRoute('zz/settings', ZzPageSettings::class);

    $user = NoerdUser::factory()->adminUser()->create();
    $this->actingAs($user);
    NoerdSettings::query()->updateOrCreate(['tenant_id' => $user->selected_tenant_id], ['currency' => 'CHF', 'locale' => 'de-CH']);
});

afterEach(function (): void {
    File::deleteDirectory(appConfigsPath('zzsettings'));
    File::deleteDirectory(TemporaryUpload::directory());
});

it('shows the form of the settings YAML on the page named after it', function (): void {
    $this->get(route('zz.settings'))
        ->assertOk()
        ->assertInertia(fn(Assert $page) => $page
            ->component('zzsettings/ZzSettingsPage')
            ->where('screen', 'settings')
            ->where('detail.record.currency', 'CHF')
            ->where('detail.urls.save', '/zz/settings')
            ->where('detail.page.canSave', true)
            ->where('detail.page.description', 'How the tenant counts')
            ->where('detail.form.tabs', fn($tabs): bool => collect($tabs)->map(fn(array $tab): array => [$tab['kind'], $tab['number'], $tab['label']])->all() === [['panel', 1, 'Money'], ['panel', 2, 'Region']])
            ->where('detail.form.panels.1.number', 2));
});

it('saves only what the form writes, by the rules of the field and the class', function (): void {
    $this->putJson(route('zz.settings.update'), ['record' => ['currency' => '']])->assertJsonValidationErrors('currency');
    $this->putJson(route('zz.settings.update'), ['record' => ['currency' => 'EURO']])->assertJsonValidationErrors('currency');

    $this->putJson(route('zz.settings.update'), ['record' => ['currency' => 'USD', 'locale' => 'fr-FR', 'tenant_id' => 999]])
        ->assertOk()
        ->assertJsonPath('flash.message', __('Saved'));

    expect(NoerdSettings::query()->sole()->only(['currency', 'locale']))->toBe(['currency' => 'USD', 'locale' => 'de-CH']);
});

it('exists only while the YAML names the screen', function (): void {
    writeScreenYaml('zzsettings::zz-settings-page', ['channels' => ['mcp']], 'settings');
    StaticConfigHelper::flushRuntimeCaches();

    $this->get(route('zz.settings'))->assertNotFound();
    $this->putJson(route('zz.settings.update'), ['record' => ['currency' => 'USD']])->assertNotFound();

    expect(ResourceRoutes::opens('zz.settings'))->toBeFalse();
});

it('refuses the page without the read permission', function (): void {
    Gate::define(AccessHelper::OBJECT_READ_GATE, fn(): bool => false);

    $this->get(route('zz.settings'))->assertForbidden();
});

it('refuses a save without the write permission', function (): void {
    allowOnlyReading();

    $this->get(route('zz.settings'))->assertInertia(fn(Assert $page) => $page->where('detail.page.canSave', false));
    $this->putJson(route('zz.settings.update'), ['record' => ['currency' => 'USD']])->assertForbidden();

    expect(NoerdSettings::query()->sole()->currency)->toBe('CHF');
});

it('names the settings of a route line after their app and further ones after their YAML', function (): void {
    zzSettingsRoute('zz/image-settings', ZzImageSettings::class);

    expect(app(SettingsRegistry::class)->keyOf(ZzPageSettings::class))->toBe('zzsettings')
        ->and(app(SettingsRegistry::class)->keyOf(ZzImageSettings::class))->toBe('zz-image-settings');
});

it('finds the settings of a route line while the routes are cached', function (): void {
    app()->instance('routes.cached', true);

    expect((new SettingsRegistry())->classOf('zzsettings'))->toBe(ZzPageSettings::class);
});

it('stores an uploaded image of the form and keeps the stored one when it travels along', function (): void {
    Storage::fake('public');
    Schema::table('noerd_settings', fn(Blueprint $table) => $table->string('locale')->nullable()->change());
    app()->instance(MediaResolverContract::class, new NullMediaResolverService());
    zzSettingsRoute('zz/image-settings', ZzImageSettings::class);

    $reference = $this->post(route('noerd.uploads.store'), ['kind' => 'image', 'files' => [UploadedFile::fake()->image('logo.png', 20, 20)]], ['Accept' => 'application/json'])
        ->assertCreated()
        ->json('uploads.0.reference');

    $this->putJson(route('zz.image-settings.update'), ['record' => ['locale' => $reference]])->assertOk();
    $stored = (string) NoerdSettings::query()->sole()->locale;

    expect($stored)->toStartWith('/storage/uploads/')
        ->and(Storage::disk('public')->allFiles())->toHaveCount(1);

    $this->putJson(route('zz.image-settings.update'), ['record' => ['locale' => $stored]])->assertOk();

    expect(NoerdSettings::query()->sole()->locale)->toBe($stored)
        ->and(Storage::disk('public')->allFiles())->toHaveCount(1);
});

it('hands out the values the form and its conditions read, and never a secret', function (): void {
    zzSettingsRoute('zz/secret', ZzSecretSettings::class);

    $record = $this->get(route('zz.secret'))->assertOk()->inertiaProps('detail.record');

    expect($record)->toHaveKeys(['currency', 'locale', 'default_language'])
        ->not->toHaveKeys(['tenant_id', 'id'])
        ->and($record['locale'])->toBeNull();
});

it('keeps a stored secret the form sends empty and stores a new one', function (string $sent, string $stored): void {
    zzSettingsRoute('zz/secret', ZzSecretSettings::class);

    $this->putJson(route('zz.secret.update'), ['record' => ['currency' => 'USD', 'locale' => $sent]])->assertOk();

    expect(NoerdSettings::query()->sole()->only(['currency', 'locale']))->toBe(['currency' => 'USD', 'locale' => $stored]);
})->with([
    'left empty' => ['', 'de-CH'],
    'a new one' => ['new', 'new'],
]);
