<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia;
use Noerd\Enums\Profile;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdCollection;
use Noerd\Models\NoerdCollectionEntry;
use Noerd\Models\NoerdLanguage;
use Noerd\Models\NoerdSettings;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Resources\Core\NoerdLanguageResource;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceGateway;
use Noerd\Tests\Support\SetupScreenLayouts;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, SetupScreenLayouts::class);

function zzPlaces(NoerdTenant $tenant): NoerdCollection
{
    return inTenant($tenant, fn(): NoerdCollection => NoerdCollection::query()->firstOrCreate(['collection_key' => 'ZZ-PLACES'], ['name' => 'Zz Places']));
}

/**
 * @param  array<string, mixed>  $data
 */
function zzPlaceEntry(NoerdCollection $collection, array $data, int $sort = 0): NoerdCollectionEntry
{
    return inTenant($collection->tenant_id, fn(): NoerdCollectionEntry => NoerdCollectionEntry::create(['collection_id' => $collection->id, 'data' => $data, 'sort_order' => $sort]));
}

/**
 * @return Builder<NoerdCollectionEntry>
 */
function zzPlaceEntries(): Builder
{
    return NoerdCollectionEntry::query()->whereRelation('collection', 'collection_key', 'ZZ-PLACES');
}

beforeEach(function (): void {
    $this->admin = NoerdUser::factory()->adminUser()->create();
    $this->tenant = $this->admin->tenants()->first();
    $this->actingAs($this->admin);
    addTenantLanguage($this->tenant->id);
    $this->writeLanguageScreens();
    $this->writeSettingsScreen();
    $this->collectionPath = $this->writePlacesCollection();
});

afterEach(fn() => File::delete($this->collectionPath));

describe('languages', function (): void {
    it('lists the languages of the tenant', function (): void {
        $this->get(route('noerd.languages.index'))
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->component('noerd/SetupLanguagesList')
                ->where('list.title', 'Zz Languages')
                ->has('list.rows', 2));
    });

    it('puts a new language at the end', function (): void {
        $this->get(route('noerd.languages.create'))
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->component('noerd/SetupLanguageDetail')
                ->where('detail.record.sort_order', 2)
                ->where('detail.record.is_active', true));
    });

    it('offers the installed translations the tenant does not have', function (): void {
        $this->get(route('noerd.languages.create'))
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->where('detail.form.panels.0.block.fields.0.field.options', fn($options): bool => collect($options)->pluck('value')->contains('fr')
                    && collect($options)->pluck('value')->intersect(['en', 'de'])->isEmpty()));
    });

    it('changes a language without a translation the tenant has', function (): void {
        $language = NoerdLanguage::query()->create(['code' => 'xx', 'name' => 'Zz', 'is_active' => true, 'sort_order' => 3]);

        $this->put(route('noerd.languages.update', ['modelId' => $language->id]), ['record' => ['code' => 'xx', 'name' => 'Renamed']])
            ->assertSessionHasNoErrors();

        expect($language->refresh()->name)->toBe('Renamed');
    });

    it('names a language after the chosen code while nobody wrote a name', function (): void {
        $choose = app(NoerdLanguageResource::class)->reactions()['code'];

        expect($choose(['code' => 'fr', 'name' => ''], null)['name'])->toBe('Français')
            ->and($choose(['code' => 'fr', 'name' => 'Deutsch'], null)['name'])->toBe('Français')
            ->and($choose(['code' => 'fr', 'name' => 'My French'], null)['name'])->toBe('My French');
    });

    it('edits translatable fields in the chosen language, never in one the tenant does not have', function (): void {
        $this->postJson(route('noerd.languages.select'), ['code' => 'de'])->assertOk()->assertJsonPath('language', 'de');
        $this->postJson(route('noerd.languages.select'), ['code' => 'xx'])->assertJsonPath('language', 'de');

        expect(NoerdLanguage::selectedCode())->toBe('de');
    });
});

describe('setup collections', function (): void {
    it('lists the entries of the collection the URL names, in the chosen language', function (): void {
        $places = zzPlaces($this->tenant);
        zzPlaceEntry($places, ['name' => ['en' => 'Germany', 'de' => 'Deutschland'], 'code' => 'DE'], 2);
        zzPlaceEntry($places, ['name' => ['en' => 'Austria', 'de' => 'Österreich'], 'code' => 'AT'], 1);
        zzPlaceEntry(zzPlaces(NoerdTenant::factory()->create()), ['name' => ['en' => 'Foreign'], 'code' => 'XX']);

        $this->get(route('noerd.collections.index', ['collection' => 'zz-places']))
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->component('noerd/SetupCollectionsList')
                ->where('list.title', 'Zz Places')
                ->has('list.rows', 2)
                ->where('list.columns.0.field', 'data.name')
                ->where('list.columns.0.translatable', true)
                ->where('list.columns.1.field', 'data.code')
                ->where('list.columns.1.translatable', false)
                ->where('list.rows.0.cells.0.text', 'Austria')
                ->where('list.rows.0.cells.1.text', 'AT')
                ->where('list.rows.0.link.url', fn($url) => str_contains($url, 'collection=zz-places'))
                ->where('list.header.filters.0.field', 'language')
                ->where('list.header.filters.0.value', 'en')
                ->where('list.header.primary.0.link.url', route('noerd.collections.create', ['collection' => 'zz-places'], false)));

        Inertia::flushShared();

        $this->get(route('noerd.collections.index', ['collection' => 'zz-places', 'filter' => ['language' => 'de']]))
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->where('list.rows.0.cells.0.text', 'Österreich')
                ->where('list.header.filters.0.value', 'de'));

        expect(NoerdLanguage::selectedCode())->toBe('de');
    });

    it('searches the texts of an entry in every language and takes a percent sign literally', function (string $search, array $found): void {
        $places = zzPlaces($this->tenant);
        zzPlaceEntry($places, ['name' => ['en' => 'Germany', 'de' => 'Deutschland'], 'code' => 'DE'], 1);
        zzPlaceEntry($places, ['name' => ['en' => 'Austria 100%', 'de' => 'Österreich'], 'code' => 'AT'], 2);

        $this->get(route('noerd.collections.index', ['collection' => 'zz-places', 'search' => $search]))
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->where('list.rows', fn($rows): bool => collect($rows)->map(fn($row) => $row['cells'][1]['text'])->all() === $found));
    })->with([
        'the other language' => ['utschla', ['DE']],
        'a plain field' => ['AT', ['AT']],
        'a percent sign' => ['%', ['AT']],
        'nothing' => ['Nowhere', []],
    ]);

    it('answers an unknown collection with 404', function (): void {
        $this->get(route('noerd.collections.index'))->assertNotFound();
        $this->get(route('noerd.collections.index', ['collection' => 'nothing-here']))->assertNotFound();
        $this->get(route('noerd.collections.index', ['collection' => '../zz-places']))->assertNotFound();
        $this->get(route('noerd.collections.create', ['collection' => 'nothing-here']))->assertNotFound();
    });

    it('draws the form from the definition, with the language switch', function (): void {
        $entry = zzPlaceEntry(zzPlaces($this->tenant), ['name' => ['en' => 'Germany', 'de' => 'Deutschland'], 'code' => 'DE'], 3);

        $this->get(route('noerd.collections.edit', ['modelId' => $entry->id, 'collection' => 'zz-places']))
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->component('noerd/SetupCollectionDetail')
                ->where('detail.page.modalTitle', 'Zz Place')
                ->where('detail.form.fields', ['sort_order', 'data.name', 'data.code'])
                ->where('detail.form.language', 'en')
                ->where('detail.record.data.name.de', 'Deutschland')
                ->where('detail.record.sort_order', 3)
                ->where('detail.form.panels.0.block.fields.0.element', 'language-switch')
                ->where('detail.form.panels.0.block.fields.0.field.url', route('noerd.languages.select', absolute: false))
                ->where('detail.urls.save', fn($url) => str_contains($url, 'collection=zz-places')));
    });

    it('creates an entry in the collection of the URL', function (): void {
        zzPlaces($this->tenant);

        $this->withHeaders(TestCase::FRAME_VISIT)
            ->post(route('noerd.collections.store', ['collection' => 'zz-places']), ['record' => [
                'collection' => 'units',
                'sort_order' => 4,
                'data' => ['name' => ['en' => 'France', 'de' => 'Frankreich'], 'code' => 'FR', 'smuggled' => 'x'],
            ]])
            ->assertOk()
            ->assertJsonPath('redirect', fn($url) => str_contains($url, 'collection=zz-places'));

        $entry = zzPlaceEntries()->sole();

        expect($entry->collection->collection_key)->toBe('ZZ-PLACES')
            ->and($entry->sort_order)->toBe(4)
            ->and($entry->data['code'])->toBe('FR')
            ->and($entry->data['name']['de'])->toBe('Frankreich')
            ->and($entry->data)->not->toHaveKey('smuggled');
    });

    it('validates an entry against the definition', function (): void {
        zzPlaces($this->tenant);

        $this->post(route('noerd.collections.store', ['collection' => 'zz-places']), ['record' => ['data' => ['name' => ['en' => 'France']]]])
            ->assertSessionHasErrors('data.code');

        expect(zzPlaceEntries()->count())->toBe(0);
    });

    it('updates and deletes an entry', function (): void {
        $entry = zzPlaceEntry(zzPlaces($this->tenant), ['name' => ['en' => 'Germany'], 'code' => 'DE']);

        $this->put(route('noerd.collections.update', ['modelId' => $entry->id, 'collection' => 'zz-places']), ['record' => ['sort_order' => 9, 'data' => ['name' => ['en' => 'Germany'], 'code' => 'GER']]])
            ->assertRedirect();

        expect($entry->fresh()->data['code'])->toBe('GER')
            ->and($entry->fresh()->sort_order)->toBe(9);

        $this->delete(route('noerd.collections.destroy', ['modelId' => $entry->id, 'collection' => 'zz-places']))->assertRedirect();

        expect(zzPlaceEntries()->count())->toBe(0);
    });

    it('never reaches the entry of another tenant', function (): void {
        $foreign = zzPlaceEntry(zzPlaces(NoerdTenant::factory()->create()), ['name' => ['en' => 'Foreign'], 'code' => 'XX']);

        $this->get(route('noerd.collections.edit', ['modelId' => $foreign->id, 'collection' => 'zz-places']))->assertNotFound();
        $this->put(route('noerd.collections.update', ['modelId' => $foreign->id, 'collection' => 'zz-places']), ['record' => ['data' => ['name' => ['en' => 'Taken'], 'code' => 'TK']]])->assertNotFound();
        $this->delete(route('noerd.collections.destroy', ['modelId' => $foreign->id, 'collection' => 'zz-places']))->assertNotFound();

        expect(NoerdCollectionEntry::query()->acrossTenants()->findOrFail($foreign->id)->data['code'])->toBe('XX');
    });

    it('refuses a person who administers nothing', function (): void {
        $this->actingAs(NoerdUser::factory()->withExampleTenant()->create());

        $this->get(route('noerd.collections.index', ['collection' => 'zz-places']))->assertForbidden();
        $this->post(route('noerd.collections.store', ['collection' => 'zz-places']), ['record' => ['data' => ['code' => 'FR']]])->assertForbidden();
    });

    it('refuses a member who administers nothing over MCP', function (): void {
        $entry = zzPlaceEntry(zzPlaces($this->tenant), ['name' => ['en' => 'Germany'], 'code' => 'DE']);
        $member = NoerdUser::factory()->create();
        $this->tenant->addMember($member, Profile::User->value);
        $context = new ResourceContext($this->tenant->id, ResourceContext::MCP, user: $member);

        expect(fn() => app(ResourceGateway::class)->rows('noerd_collection_entry', $context))->toThrow(AuthorizationException::class)
            ->and(fn() => app(ResourceGateway::class)->update('noerd_collection_entry', $context, $entry->id, ['sort_order' => 9]))->toThrow(AuthorizationException::class)
            ->and($entry->fresh()->sort_order)->toBe(0);
    });
});

describe('system settings', function (): void {
    it('shows the settings of the tenant with what to choose from', function (): void {
        $this->get(route('noerd.system-settings'))
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->component('noerd/SystemSettings')
                ->where('detail.page.modalTitle', 'Zz Settings')
                ->where('detail.page.modelId', null)
                ->where('detail.page.canDelete', false)
                ->where('screen', 'settings')
                ->where('detail.urls.save', route('noerd.system-settings.update', absolute: false))
                ->where('detail.urls.method', 'put')
                ->where('shell.selectedApp', TenantHelper::SETUP_APP)
                ->where('shell.navigation.blocks', fn($blocks): bool => collect($blocks)->flatMap(fn(array $block): array => $block['entries'])
                    ->where('isActive', true)->pluck('link.url')->all() === [route('noerd.system-settings', absolute: false)])
                ->where('detail.form.fields', ['currency', 'locale', 'default_language'])
                ->where('detail.record.default_language', 'en')
                ->where('detail.form.panels.0.block.fields.0.field.options', fn($options) => collect($options)->contains('value', 'EUR')));
    });

    it('stores what the form sends', function (): void {
        $this->put(route('noerd.system-settings.update'), ['record' => [
            'currency' => 'USD',
            'locale' => 'de-AT',
            'default_language' => 'de',
            'tenant_id' => 999,
        ]])->assertRedirect();

        expect(NoerdSettings::query()->sole()->only(['currency', 'locale', 'default_language']))
            ->toBe(['currency' => 'USD', 'locale' => 'de-AT', 'default_language' => 'de']);
    });

    it('answers a frame with JSON', function (): void {
        $this->withHeaders(TestCase::FRAME_VISIT)
            ->put(route('noerd.system-settings.update'), ['record' => ['currency' => 'EUR', 'locale' => 'de-DE', 'default_language' => 'en']])
            ->assertOk()
            ->assertJsonPath('flash.message', __('Saved'));
    });

    it('takes only offered values', function (): void {
        $this->put(route('noerd.system-settings.update'), ['record' => ['currency' => 'XXX', 'locale' => 'xx-XX', 'default_language' => 'zz']], TestCase::FRAME_WRITE)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['currency', 'locale', 'default_language']);

        expect(NoerdSettings::existsForTenant($this->tenant->id))->toBeFalse();
    });

    it('refuses a person who administers nothing', function (): void {
        $this->actingAs(NoerdUser::factory()->withExampleTenant()->create());

        $this->get(route('noerd.system-settings'))->assertForbidden();
        $this->put(route('noerd.system-settings.update'), ['record' => ['currency' => 'USD']])->assertForbidden();
    });
});
