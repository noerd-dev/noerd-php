<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Noerd\Helpers\AccessHelper;
use Noerd\Http\Controllers\ResourceController;
use Noerd\Models\NoerdLanguage;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Resources\Core\NoerdLanguageResource;
use Noerd\Resources\ResourceRegistry;
use Noerd\Tests\Support\SetupScreenLayouts;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, SetupScreenLayouts::class);

final class ZzHookedLanguageResource extends NoerdLanguageResource
{
    public static function ownsModel(): bool
    {
        return false;
    }

    public function defaults(array $given = []): array
    {
        return [...parent::defaults($given), 'sort_order' => 42, 'name' => $given['name'] ?? null];
    }

    public function listLayout(array $config, array $query): array
    {
        return [...$config, 'title' => 'Hooked ' . ($query['hint'] ?? '')];
    }

    public function detailLayout(array $layout, array $query, ?string $modelId): array
    {
        return [...$layout, 'readOnly' => ($query['locked'] ?? null) === '1', 'saveConfirm' => 'Save now?', 'language' => 'zz'];
    }

    public function listProps(array $query): array
    {
        return ['hint' => $query['hint'] ?? null];
    }

    public function detailProps(?Model $record, array $query, bool $readOnly = false): array
    {
        return ['shown' => [$record?->getAttribute('code'), $readOnly]];
    }

    public function performCreate(array $data): Model
    {
        $record = parent::performCreate([...$data, 'sort_order' => 7]);
        $this->answer("Stored {$record->getAttribute('code')}", $record);

        return $record;
    }
}

function zzPageLanguage(int $tenantId, string $code, bool $default = false): NoerdLanguage
{
    return inTenant($tenantId, fn(): NoerdLanguage => NoerdLanguage::query()->create([
        'code' => $code, 'name' => mb_strtoupper($code), 'is_active' => true, 'is_default' => $default, 'sort_order' => 1,
    ]));
}

beforeEach(function (): void {
    $this->writeLanguageScreens();
    app(ResourceRegistry::class)->register(ZzHookedLanguageResource::class, 'zz_hooked_language', [...NoerdLanguageResource::contract(), 'plural' => 'zz_hooked_languages']);

    Route::middleware('noerd')->group(function (): void {
        Route::noerd('zz-bare', NoerdLanguageResource::class)->name('zz.bare');
        Route::noerd('zz-hooked', ZzHookedLanguageResource::class)->name('zz.hooked');
        Route::noerd('zz-unedited', ZzHookedLanguageResource::class)->name('zz.unedited')->except(['edit', 'update']);
    });
    Route::getRoutes()->refreshNameLookups();

    $user = NoerdUser::factory()->adminUser()->create();
    $this->actingAs($user);

    NoerdLanguage::query()->delete();
    $this->german = zzPageLanguage((int) $user->selected_tenant_id, 'de', default: true);
    $this->english = zzPageLanguage((int) $user->selected_tenant_id, 'en');
});

describe('the pages of a resource', function (): void {
    it('renders the list on the page named after the list YAML', function (): void {
        $this->get('/zz-bare')
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->component('noerd/SetupLanguagesList')
                ->has('list.rows', 2));
    });

    it('renders the forms on the page named after the detail YAML', function (): void {
        $this->get('/zz-bare/create')
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->component('noerd/SetupLanguageDetail')
                ->where('detail.page.modelId', null)
                ->where('detail.urls.save', '/zz-bare')
                ->where('detail.urls.destroy', null)
                ->where('detail.urls.index', '/zz-bare'));

        $this->get("/zz-bare/{$this->english->id}/edit")
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->component('noerd/SetupLanguageDetail')
                ->where('detail.record.code', 'en')
                ->where('detail.page.readOnly', false)
                ->where('detail.page.canSave', true)
                ->where('detail.urls.save', "/zz-bare/{$this->english->id}")
                ->where('detail.urls.destroy', "/zz-bare/{$this->english->id}"));
    });

    it('stores, updates and deletes a record and leads on to the next page', function (): void {
        $this->post('/zz-bare', ['record' => ['code' => 'fr', 'name' => 'Français', 'is_active' => true]])
            ->assertRedirect()
            ->assertSessionHas('inertia.flash_data.message', __('Saved'));

        $french = NoerdLanguage::query()->where('code', 'fr')->sole();

        $this->put("/zz-bare/{$french->id}", ['record' => ['name' => 'French']])
            ->assertRedirect(route('zz.bare.edit', ['modelId' => $french->id]));

        expect($french->refresh()->name)->toBe('French');

        $this->delete("/zz-bare/{$french->id}")->assertRedirect(route('zz.bare.index'));

        expect(NoerdLanguage::query()->whereKey($french->id)->exists())->toBeFalse();
    });

    it('never reaches a record of another tenant', function (): void {
        $foreign = zzPageLanguage(NoerdTenant::factory()->create()->id, 'it', default: true);

        $this->get("/zz-bare/{$foreign->id}")->assertNotFound();
        $this->get("/zz-bare/{$foreign->id}/edit")->assertNotFound();
        $this->put("/zz-bare/{$foreign->id}", ['record' => ['name' => 'Taken']])->assertNotFound();
        $this->delete("/zz-bare/{$foreign->id}")->assertNotFound();

        expect($foreign->refresh()->name)->toBe('IT');
    });

    it('offers no delete on the form of a record its model keeps', function (): void {
        $canDelete = fn(NoerdLanguage $language): bool => $this->get("/zz-bare/{$language->id}/edit")->assertOk()->inertiaProps('detail.page.canDelete');

        expect($canDelete($this->german))->toBeFalse()
            ->and($canDelete($this->english))->toBeTrue();
    });

    it('refuses the form of a new record to a person who may not create one', function (): void {
        allowOnlyReading();

        $this->get('/zz-bare/create')->assertForbidden();
        $this->get('/zz-bare')->assertOk();
    });

    it('leads to a new form after creating a record the person may not read', function (): void {
        Gate::define(AccessHelper::OBJECT_READ_GATE, fn(mixed $user, string $modelClass): bool => $modelClass !== NoerdLanguage::class);

        $this->post('/zz-bare', ['record' => ['code' => 'fr', 'name' => 'Français', 'is_active' => true]])->assertRedirect(route('zz.bare.create'));

        expect(NoerdLanguage::query()->where('code', 'fr')->exists())->toBeTrue();
    });

    it('come only from the routes of Route::noerd()', function (): void {
        Route::middleware('noerd')->get('zz-bare-own', [ResourceController::class, 'index'])->name('zz.bare-own');
        $this->withoutExceptionHandling();

        expect(fn() => $this->get('/zz-bare-own'))->toThrow(LogicException::class, 'registered with Route::noerd()');
    });
});

describe('the record to read', function (): void {
    beforeEach(function (): void {
        fakeScreenLayout('noerd::setup-language-detail', ['description' => 'Read as it is stored', 'fields' => [
            ['field' => 'code', 'label' => 'Code', 'type' => 'select', 'options' => [['value' => 'en', 'label' => 'English']]],
            ['field' => 'is_active', 'label' => 'Active', 'type' => 'checkbox'],
            ['field' => 'name', 'label' => 'Name', 'type' => 'phone'],
            ['field' => 'sort_order', 'label' => 'Order', 'type' => 'text'],
        ]]);
    });

    it('shows the form of the record without inputs', function (): void {
        $edit = $this->get("/zz-bare/{$this->english->id}/edit")->assertOk()->inertiaProps('detail');

        $this->get("/zz-bare/{$this->english->id}")
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->component('noerd/SetupLanguageDetail')
                ->where('detail.record.code', 'en')
                ->where('detail.page.readOnly', true)
                ->where('detail.page.canSave', false)
                ->where('detail.page.canDelete', false)
                ->where('detail.page.canSave', false)
                ->where('detail.page.shortcuts', [])
                ->where('detail.page.theme', 'display')
                ->where('detail.form.fields', [])
                ->where('detail.urls.save', null)
                ->where('detail.urls.destroy', null)
                ->where('detail.page.modalTitle', $edit['page']['modalTitle'])
                ->where('detail.form.tabs', $edit['form']['tabs'])
                ->has('detail.form.panels.0.block.fields', count($edit['form']['panels'][0]['block']['fields']))
                ->where('detail.form.panels.0.block.fields', fn($fields): bool => collect($fields)->every(fn(array $field): bool => ($field['theme'] ?? 'display') === 'display')));
    });

    it('carries every value as the text the page draws', function (): void {
        $this->english->update(['name' => '+49 911 123-456']);

        $this->get("/zz-bare/{$this->english->id}")
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->where('detail.form.panels.0.block.fields', fn($fields): bool => collect($fields)->pluck('field.resolved.display', 'name')->all() === [
                    'code' => ['format' => 'select', 'text' => 'English', 'phone' => ''],
                    'is_active' => ['format' => 'boolean', 'text' => __('Yes'), 'phone' => ''],
                    'name' => ['format' => 'phone', 'text' => '+49 911 123-456', 'phone' => '+49911123456'],
                    'sort_order' => ['format' => 'text', 'text' => '1', 'phone' => ''],
                ]));
    });

    it('leaves out these texts in the form to edit', function (): void {
        $this->get("/zz-bare/{$this->english->id}/edit")
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->where('detail.page.description', 'Read as it is stored')
                ->where('detail.form.panels.0.block.fields', fn($fields): bool => collect($fields)->every(fn(array $field): bool => ! isset($field['field']['resolved']['display']))));
    });
});

describe('what a resource adds to its pages', function (): void {
    it('changes the layout of the list and hands the page props of its own', function (): void {
        $this->get('/zz-hooked?hint=now')
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page->where('hint', 'now')->where('list.title', 'Hooked now'));
    });

    it('hands the form the record, its question before a save and its language', function (): void {
        $this->get("/zz-hooked/{$this->english->id}/edit")
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->where('shown', ['en', false])
                ->where('detail.page.saveConfirm', 'Save now?')
                ->where('detail.form.language', 'zz')
                ->where('detail.page.canSave', true));

        $this->get("/zz-hooked/{$this->english->id}")->assertInertia(fn(AssertableInertia $page) => $page->where('shown', ['en', true]));
    });

    it('offers neither save nor delete on a form its layout locks', function (): void {
        $this->get("/zz-hooked/{$this->english->id}/edit?locked=1")
            ->assertInertia(fn(AssertableInertia $page) => $page->where('detail.page.canSave', false)->where('detail.page.canDelete', false));
    });

    it('starts a new record with its defaults, reading what the URL gives', function (): void {
        $this->get('/zz-hooked/create?name=Given')
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->where('shown', [null, false])
                ->where('detail.record.sort_order', 42)
                ->where('detail.record.name', 'Given'));
    });

    it('says what it answers as the message of the save and leads to the record to read without a form', function (): void {
        $this->post('/zz-unedited', ['record' => ['code' => 'fr', 'name' => 'Français', 'is_active' => true]])
            ->assertRedirect(route('zz.unedited.show', ['modelId' => NoerdLanguage::query()->where('code', 'fr')->value('id')]))
            ->assertSessionHas('inertia.flash_data.message', 'Stored fr');

        expect(NoerdLanguage::query()->where('code', 'fr')->value('sort_order'))->toBe(7);
    });
});

describe('a write from a frame', function (): void {
    it('is told where the redirect leads and what was flashed', function (): void {
        $this->post('/zz-bare', ['record' => ['code' => 'fr', 'name' => 'Français', 'is_active' => true]], TestCase::FRAME_VISIT)
            ->assertOk()
            ->assertExactJson([
                'redirect' => '/zz-bare/' . NoerdLanguage::query()->where('code', 'fr')->value('id') . '/edit',
                'flash' => ['message' => __('Saved')],
                'close' => false,
            ]);

        expect(session()->has('inertia.flash_data'))->toBeFalse();
    });

    it('is told the same after a delete', function (): void {
        $this->delete("/zz-bare/{$this->english->id}", [], TestCase::FRAME_VISIT)
            ->assertOk()
            ->assertExactJson(['redirect' => '/zz-bare', 'flash' => ['message' => __('Deleted')], 'close' => false]);
    });

    it('reads the validation errors as JSON', function (): void {
        $this->put("/zz-bare/{$this->english->id}", ['record' => ['code' => 'not a code']], TestCase::FRAME_VISIT)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code']);
    });
});

describe('a write the domain refuses', function (): void {
    it('tells a frame why', function (): void {
        $this->delete("/zz-bare/{$this->german->id}", [], TestCase::FRAME_VISIT)
            ->assertUnprocessable()
            ->assertExactJson(['message' => __('The default language cannot be deleted.'), 'conflict' => false]);

        expect(NoerdLanguage::query()->whereKey($this->german->id)->exists())->toBeTrue();
    });

    it('sends a full page back with the reason', function (): void {
        $this->from('/zz-bare')
            ->delete("/zz-bare/{$this->german->id}")
            ->assertRedirect('/zz-bare')
            ->assertSessionHas('inertia.flash_data.error', __('The default language cannot be deleted.'));
    });

    it('names a record somebody else changed a conflict', function (): void {
        $this->put("/zz-bare/{$this->english->id}", ['record' => ['name' => 'Mine'], 'version' => '2000-01-01T00:00:00+00:00'], TestCase::FRAME_VISIT)
            ->assertConflict()
            ->assertJsonPath('conflict', true);

        expect($this->english->refresh()->name)->toBe('EN');
    });
});
