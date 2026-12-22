<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Noerd\Data\RelationFieldDefinition;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Models\NoerdLanguage;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Resources\Core\NoerdLanguageResource;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Services\ListRecordsService;
use Noerd\Services\RelationFieldRegistryService;
use Noerd\Tests\Support\SetupScreenLayouts;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, SetupScreenLayouts::class);

const ZZ_BULK_ACTIONS = [
    ['label' => 'Deactivate', 'action' => 'zz_deactivate_language'],
    ['label' => 'Plan', 'route' => 'zz.languages.create', 'arguments' => ['origin' => 'list']],
];

/**
 * @param  list<array<string, mixed>>  $bulkActions
 */
function zzLanguageList(array $bulkActions = ZZ_BULK_ACTIONS, bool $bulkDelete = true, ?string $activeDefault = null): void
{
    fakeScreenLayout('noerd::setup-languages-list', fn(array $layout): array => [
        ...$layout,
        'enableBulkDelete' => $bulkDelete,
        'bulkActions' => $bulkActions,
        'columns' => [
            ...array_filter($layout['columns'], fn(array $column): bool => $column['field'] !== 'action'),
            ['field' => 'action', 'actions' => [
                ['label' => 'Ping', 'action' => 'zz_ping_language', 'confirm' => 'Zz question of the YAML'],
                ['label' => 'Nobody knows', 'action' => 'zzUnknown'],
                ['label' => 'Open', 'route' => 'zz.languages.edit', 'arguments' => ['modelId' => '$id']],
            ]],
        ],
        'filters' => [[
            'field' => 'is_active',
            'label' => 'Active',
            'options' => [['value' => '1', 'label' => 'Yes'], ['value' => '0', 'label' => 'No']],
            'default' => $activeDefault,
        ]],
    ]);
}

function zzLanguage(int $tenantId, string $code, bool $default = false): NoerdLanguage
{
    return inTenant($tenantId, fn(): NoerdLanguage => NoerdLanguage::query()->create([
        'code' => $code, 'name' => mb_strtoupper($code), 'is_active' => true, 'is_default' => $default, 'sort_order' => 1,
    ]));
}

beforeEach(function (): void {
    $this->writeLanguageScreens();
    Route::middleware('noerd')->group(fn() => Route::noerd('zz-languages', NoerdLanguageResource::class)->name('zz.languages'));
    Route::getRoutes()->refreshNameLookups();
    zzLanguageList();

    // Only a step a screen names runs, so a view of the list names the ones of the fixture.
    File::ensureDirectoryExists(appConfigsPath('setup/lists'));
    putScreenYaml(appConfigsPath('setup/lists/setup-languages-list--zz-steps.yml'), implode("\n", [
        'title: Zz steps',
        'columns:',
        '  - field: code',
        '    label: Code',
        '  - field: action',
        '    actions:',
        '      - label: Ping',
        '        action: zz_ping_language',
        '      - label: Leave',
        '        action: zz_leave_language',
        'bulkActions:',
        '  - label: Deactivate',
        '    action: zz_deactivate_language',
    ]));
    app(ResourceDirectory::class)->addNamespace('Noerd\\Tests\\Support\\LanguageSteps\\Resources');
    StaticConfigHelper::flushRuntimeCaches();

    $user = NoerdUser::factory()->adminUser()->create();
    $this->actingAs($user);

    NoerdLanguage::query()->delete();
    [$this->german, $this->english, $this->french] = array_map(
        fn(string $code): NoerdLanguage => zzLanguage((int) $user->selected_tenant_id, $code, default: $code === 'de'),
        ['de', 'en', 'fr'],
    );
});

afterEach(function (): void {
    File::delete(appConfigsPath('setup/lists/setup-languages-list--zz-steps.yml'));
    StaticConfigHelper::flushRuntimeCaches();
});

describe('the header', function (): void {
    it('offers the dropdown filters and the bulk actions', function (): void {
        $this->get('/zz-languages?filter[is_active]=1&search=e')
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->where('list.header.filters.0.field', 'is_active')
                ->where('list.header.filters.0.kind', 'picklist')
                ->where('list.header.filters.0.value', '1')
                ->where('list.header.filters.0.valueLabel', 'Yes')
                ->where('list.header.filters.0.options', [['value' => '1', 'label' => 'Yes'], ['value' => '0', 'label' => 'No']])
                ->where('list.multiSelect', true)
                ->where('list.bulkActions.0.name', 'delete_selected')
                ->where('list.bulkActions.0.variant', 'danger')
                ->where('list.bulkActions.0.url', '/zz-languages/bulk/delete_selected')
                ->where('list.bulkActions.0.confirm', 'Delete the selected entries?')
                ->where('list.bulkActions.1.name', 'zz_deactivate_language'));
    });

    it('says which bulk actions and row steps cannot be undone', function (): void {
        $list = $this->get('/zz-languages?view=zz-steps')->assertOk()->inertiaProps('list');

        expect(array_column($list['bulkActions'], 'destructive', 'name'))->toBe(['zz_deactivate_language' => true])
            ->and(array_column(collect($list['rows'][0]['cells'])->firstWhere('kind', 'rowActions')['actions'], 'destructive', 'label'))->toBe(['Ping' => false, 'Leave' => true]);

        expect(array_column($this->get('/zz-languages')->inertiaProps('list.bulkActions'), 'destructive', 'name'))
            ->toBe(['delete_selected' => true, 'zz_deactivate_language' => true, 'zz.languages.create' => false]);
    });

    it('ticks rows only while there is a bulk action, the bulk delete included', function (): void {
        zzLanguageList(bulkActions: []);

        $this->get('/zz-languages')
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->where('list.multiSelect', true)
                ->where('list.bulkActions', fn($actions): bool => collect($actions)->pluck('name')->all() === ['delete_selected']));

        zzLanguageList(bulkActions: [], bulkDelete: false);

        $this->get('/zz-languages')
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->where('list.multiSelect', false)
                ->where('list.bulkActions', []));
    });

    it('ignores a choice that is no option of the dropdown', function (): void {
        $this->get('/zz-languages?filter[is_active]=zz')
            ->assertInertia(fn(AssertableInertia $page) => $page->where('list.header.filters.0.value', ''));
    });

    it('applies the default of a dropdown unless the address names a choice, an empty one included', function (): void {
        zzLanguageList(activeDefault: '1');

        $this->get('/zz-languages')
            ->assertInertia(fn(AssertableInertia $page) => $page->where('list.header.filters.0.value', '1'));

        $this->get('/zz-languages?filter[is_active]=')
            ->assertInertia(fn(AssertableInertia $page) => $page->where('list.header.filters.0.value', ''));
    });

    it('opens a dialog with the ticked rows for a bulk action that names a route', function (): void {
        $this->get('/zz-languages')
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->where('list.bulkActions.0.modal', false)
                ->where('list.bulkActions.2.name', 'zz.languages.create')
                ->where('list.bulkActions.2.modal', true)
                ->where('list.bulkActions.2.url', '/zz-languages/create?origin=list'));
    });

    it('ticks rows to hand back in a list opened to pick several', function (): void {
        $this->get('/zz-languages?select=many')
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->where('list.select', true)
                ->where('list.multiSelect', true)
                ->where('list.returnsSelection', true)
                ->where('list.bulkActions', [])
                ->where('list.rows.0.values', fn($values): bool => ! empty($values)));
    });

    it('hands a picker the columns of the list and what a relation field shows, and no other field', function (): void {
        fakeScreenLayout('noerd::setup-languages-list', fn(array $layout): array => [...$layout, 'columns' => [
            ['field' => 'name', 'label' => 'Name'],
            ['field' => 'sort_order', 'label' => 'Sort', 'show' => false],
        ]]);

        $keys = fn(): array => collect($this->get('/zz-languages?select=1')->assertOk()->inertiaProps('list.rows.0.values'))->keys()->sort()->values()->all();

        expect($keys())->toBe(['id', 'name', 'sort_order']);

        app(RelationFieldRegistryService::class)->register('zzLanguageRelation', RelationFieldDefinition::model(
            'zz.languages.index',
            modelClass: NoerdLanguage::class,
            titleResolver: 'code',
            recordFields: ['is_default'],
        ));

        expect($keys())->toBe(['code', 'id', 'is_default', 'name', 'sort_order']);
    });

    it('offers no selection in a list to pick from', function (): void {
        $this->get('/zz-languages?select=1')
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->where('list.multiSelect', false)
                ->where('list.returnsSelection', false)
                ->where('list.bulkActions', []));
    });

    it('offers no header button in a list to pick from', function (): void {
        $this->get('/zz-languages')
            ->assertInertia(fn(AssertableInertia $page) => $page->where('list.header.primary.0.label', 'Zz New'));

        foreach (['1', 'many'] as $select) {
            $this->get("/zz-languages?select={$select}")
                ->assertInertia(fn(AssertableInertia $page) => $page
                    ->where('list.header.primary', [])
                    ->where('list.header.secondary', []));
        }
    });

    it('names each row of a picker by the title the list shows', function (): void {
        $this->get('/zz-languages?select=1')
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->where('list.rows', fn($rows): bool => collect($rows)->every(fn(array $row): bool => $row['title'] === $row['values']['name'] && $row['title'] !== '')));

        $this->get('/zz-languages')
            ->assertInertia(fn(AssertableInertia $page) => $page->where('list.rows.0.title', null));
    });
});

describe('the row menu', function (): void {
    it('leaves the width to the other columns', function (): void {
        $this->get('/zz-languages')
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->where('list.columns', function ($columns): bool {
                    $widths = collect($columns)->pluck('widthPercent', 'field');

                    return (float) $widths['action'] === 0.0 && abs($widths->sum() - 100) < 0.1;
                }));
    });

    it('lists its links and actions, without an action nobody declares', function (): void {
        $this->get('/zz-languages?sort=code')
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->where('list.rows.0.cells', function ($cells): bool {
                    $menu = collect($cells)->last();

                    return $menu['kind'] === 'rowActions'
                        && array_column($menu['actions'], 'label') === ['Ping', 'Open']
                        && $menu['actions'][0]['url'] === "/zz-languages/{$this->german->id}/actions/zz_ping_language"
                        && $menu['actions'][0]['confirm'] === 'Really?'
                        && $menu['actions'][1]['link'] === ['url' => "/zz-languages/{$this->german->id}/edit", 'modal' => true, 'newTab' => false];
                }));
    });

    it('runs an action of the resource and answers with its message', function (): void {
        $this->postJson("/zz-languages/{$this->english->id}/actions/zz_ping_language")
            ->assertOk()
            ->assertExactJson(['redirect' => null, 'flash' => ['message' => "Pinged {$this->english->id}"], 'close' => false]);
    });

    it('hands a redirect of the action to the client', function (): void {
        $this->postJson("/zz-languages/{$this->english->id}/actions/zz_leave_language")
            ->assertOk()
            ->assertJsonPath('redirect', '/zz-elsewhere');

        $this->post("/zz-languages/{$this->english->id}/actions/zz_leave_language")->assertRedirect('/zz-elsewhere');
    });

    it('knows no action nobody declares', function (): void {
        $this->postJson("/zz-languages/{$this->english->id}/actions/zzUnknown")->assertNotFound();
    });

    it('knows no action that no screen names', function (): void {
        fakeScreenLayout('noerd::setup-languages-list', ['columns' => [['field' => 'code', 'label' => 'Code']]]);
        File::delete(appConfigsPath('setup/lists/setup-languages-list--zz-steps.yml'));
        StaticConfigHelper::flushRuntimeCaches();

        $this->postJson("/zz-languages/{$this->english->id}/actions/zz_ping_language")->assertNotFound();
    });

    it('runs no action for somebody who may only read', function (): void {
        allowOnlyReading();

        $this->postJson("/zz-languages/{$this->english->id}/actions/zz_ping_language")->assertForbidden();
    });

    it('never runs an action on a record of another tenant', function (): void {
        $foreign = zzLanguage(NoerdTenant::factory()->create()->id, 'it', default: true);

        $this->postJson("/zz-languages/{$foreign->id}/actions/zz_ping_language")->assertNotFound();
    });
});

describe('bulk actions', function (): void {
    it('deletes the ticked rows and says why one stays', function (): void {
        $this->postJson('/zz-languages/bulk/delete_selected', ['ids' => [$this->english->id, $this->french->id]])
            ->assertOk()
            ->assertJsonPath('flash.message', 'Deleted');

        expect(NoerdLanguage::query()->pluck('code')->all())->toBe(['de']);

        $this->postJson('/zz-languages/bulk/delete_selected', ['ids' => [$this->german->id]])
            ->assertUnprocessable()
            ->assertJsonPath('message', fn(string $message): bool => str_contains($message, '0/1'));

        expect(NoerdLanguage::query()->count())->toBe(1);
    });

    it('offers and runs no bulk delete without the delete permission', function (): void {
        allowOnlyReading();

        $this->get('/zz-languages')
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->where('list.bulkActions', fn($actions): bool => ! collect($actions)->contains('name', 'delete_selected')));

        $this->postJson('/zz-languages/bulk/delete_selected', ['ids' => [$this->english->id]])->assertForbidden();

        expect(NoerdLanguage::query()->count())->toBe(3);
    });

    it('offers and runs a step by its own permission', function (): void {
        $path = appConfigsPath('setup/lists/setup-languages-list--zz-steps.yml');
        File::put($path, str_replace("bulkActions:\n", "bulkActions:\n  - label: Cite\n    action: zz_cite_language\n", File::get($path)));
        fakeScreenLayout('noerd::setup-languages-list', [
            'columns' => [['field' => 'code'], ['field' => 'action', 'actions' => [
                ['label' => 'Cite', 'action' => 'zz_cite_language'],
                ['label' => 'Deactivate', 'action' => 'zz_deactivate_language'],
            ]]],
            'bulkActions' => [
                ['label' => 'Cite', 'action' => 'zz_cite_language'],
                ['label' => 'Deactivate', 'action' => 'zz_deactivate_language'],
            ],
        ]);
        StaticConfigHelper::flushRuntimeCaches();
        allowOnlyReading();

        $list = $this->get('/zz-languages')->assertOk()->inertiaProps('list');

        expect(array_column($list['bulkActions'], 'name'))->toBe(['zz_cite_language'])
            ->and(array_column(collect($list['rows'][0]['cells'])->firstWhere('kind', 'rowActions')['actions'], 'label'))->toBe(['Cite']);

        $this->postJson('/zz-languages/bulk/zz_cite_language', ['ids' => [$this->english->id]])->assertOk()->assertJsonPath('flash.message', 'Cited');
        $this->postJson('/zz-languages/bulk/zz_deactivate_language', ['ids' => [$this->english->id]])->assertForbidden();

        expect($this->english->refresh()->is_active)->toBeTruthy();
    });

    it('runs an action of the resource on every ticked row', function (): void {
        $this->postJson('/zz-languages/bulk/zz_deactivate_language', ['ids' => [$this->english->id, $this->french->id]])
            ->assertOk()
            ->assertJsonPath('flash.message', 'Deactivated');

        expect(NoerdLanguage::query()->where('is_active', false)->pluck('code')->sort()->values()->all())->toBe(['en', 'fr']);
    });

    it('refuses an action the list does not declare', function (): void {
        zzLanguageList(bulkDelete: false);

        $this->postJson('/zz-languages/bulk/delete_selected', ['ids' => [$this->english->id]])->assertForbidden();

        expect(NoerdLanguage::query()->count())->toBe(3);
    });

    it('refuses a step that runs on one record at a time, also when the list names it', function (): void {
        zzLanguageList([['label' => 'Ping', 'action' => 'zz_ping_language']]);

        $this->postJson('/zz-languages/bulk/zz_ping_language', ['ids' => [$this->english->id, $this->french->id]])->assertForbidden();
    });

    it('never touches a ticked row of another tenant and says so', function (): void {
        $foreign = zzLanguage($otherTenant = NoerdTenant::factory()->create()->id, 'it', default: true);

        $this->postJson('/zz-languages/bulk/zz_deactivate_language', ['ids' => [$this->english->id, $foreign->id]])
            ->assertUnprocessable()
            ->assertJsonPath('message', fn(string $message): bool => str_contains($message, '1/2'));

        expect(inTenant($otherTenant, fn(): bool => (bool) NoerdLanguage::query()->whereKey($foreign->id)->value('is_active')))->toBeTrue();
    });

    it('needs a selection', function (): void {
        $this->postJson('/zz-languages/bulk/zz_deactivate_language', ['ids' => []])->assertUnprocessable();
    });
});

it('shows at most as many rows per page as the screen channel allows', function (string $query): void {
    config(['noerd.resources.channels.screen.max_per_page' => 30]);

    $this->get("/zz-languages{$query}")
        ->assertOk()
        ->assertInertia(fn(AssertableInertia $page) => $page
            ->where('list.pagination.perPage', 30)
            ->where('list.pagination.perPageOptions', [10, 25, 30]));
})->with([
    'asked for more' => ['?per_page=200'],
    'asked for nothing' => [''],
]);

describe('the records of a list', function (): void {
    it('are every record the list selects, with the columns it shows, whatever its page', function (): void {
        $records = app(ListRecordsService::class)->read('noerd_language', ['sort' => 'code', 'search' => 'e', 'page' => '2', 'per_page' => '10']);

        expect(array_column($records->columns, 'label', 'field'))->toHaveKeys(['code', 'name'])->not->toHaveKey('action')
            ->and(array_column([...$records->rows()], 'code'))->toBe(['de', 'en']);
    });

    it('are narrowed by the filters of the list', function (): void {
        $records = app(ListRecordsService::class)->read('noerd_language', ['cf' => ['code' => 'fr']]);

        expect(array_column([...$records->rows()], 'code'))->toBe(['fr']);
    });

    it('are refused to a person who may not read them', function (): void {
        Gate::define(AccessHelper::OBJECT_READ_GATE, fn(): bool => false);

        expect(fn() => app(ListRecordsService::class)->read('noerd_language'))->toThrow(AuthorizationException::class);
    });
});
