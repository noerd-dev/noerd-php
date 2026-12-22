---
name: noerd-testing
description: "Use this skill when writing or fixing tests for code built on noerd/framework: Pest HTTP tests of list and form pages (assertInertia on the list/detail props), saves and validation as a full page and as a frame (X-Noerd-Frame: modal → JSON), the resource hooks (listLayout()/detailLayout()/screenLayout()) and record/bulk actions, resources and the ResourceGateway, custom pages and dashboards, install/update command tests, the module boundary test, factories for noerd models, and the rule that tests prove mechanics rather than the current YAML configuration. Triggers on 'write a test for the list/form/page', 'test fails after YAML change', 'how do I test the modal', 'add a factory'."
license: MIT
metadata:
  author: noerd
---

# Testing with Noerd

Tests are Pest tests inside the module (`app-modules/{module}/tests/`), never in the host project.
Screens are tested over HTTP: a list or form is a GET answering an Inertia page whose props the
server presented completely (`list.*`, `detail.*`), a write is a POST/PUT/DELETE answering a
redirect — which a frame is told as JSON (`redirect`, `flash`). There is nothing to mount and no
browser needed.
Hard rules: `noerd/framework` Boost guideline. Docs: `vendor/noerd/framework/docs/testing.md`, `using-resources.md`.

## 1. The one rule that breaks most tests

YAML under `app-configs/` is per-installation CONFIGURATION. A test that asserts its current
content is wrong by definition:

- ✗ exact column/field/tab lists, titles, which field is required, the theme, the shipped actions.
- ✓ the EFFECT: tenant isolation, a search that finds, an override that changes the rows, a rule of
  the domain that refuses, what a frame is told, a link that points at the record.
- ✓ when the effect depends on YAML, write the layout in the test: `fakeScreenLayout()` for a
  shipped screen, or write a fixture YAML at runtime. A fixture screen needs its
  `apps:` / `access:` like a shipped one — `writeScreenYaml('{app}::{name}', [...], 'list'|'detail'|'settings')`
  writes one open to every member; a test of who may use it writes its own rule.
- ✓ architecture guardrails (the boundary test) are fine.
- Tests never see the project's `app-configs/`: they read a fresh copy per process of what the core and the
  modules ship. A file there is `appConfigsPath('{app}/…')`; what an install command adds to a foreign YAML (a
  tile, a button, a quick-menu entry) is missing — write it in the test and remove it in `afterEach`.

## 2. Setup

```php
<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** What a WRITE inside a frame (a modal) sends besides its data. */
function zzThingFrame(): array
{
    return ['X-Noerd-Frame' => 'modal', 'Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'];
}

/** What a page READ into a frame sends: an Inertia visit that names the frame. */
function zzThingFrameRead(): array
{
    $version = app(\Noerd\Http\Middleware\HandleInertiaRequests::class)->version(request());

    return ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) $version, 'X-Noerd-Frame' => 'modal'];
}

beforeEach(function (): void {
    $this->user = actingAsNoerdUserForApp('INVENTORY');   // tenant + app + member, signed in, both selected
    $this->tenantId = $this->user->selected_tenant_id;
});
```

The helpers come from `src/Testing/helpers.php` of noerd/framework: suites binding `Noerd\Testing\TestCase`
get them, every other `tests/Pest.php` loads them once with `\Noerd\Testing\HelperLoader::load();`.

| Helper | Use |
|---|---|
| `actingAsNoerdUserForApp($appKey, $tenantAttributes = [], $profile = null, $appAttributes = [])` | the module fixture; `createNoerdUserForApp()` the same without signing in, `ensureTenantApp('MEDIA')` a further app row |
| `validDetailPayload(Model::class, $overrides)` | a complete factory-sourced record for `['record' => …]` |
| `assertModuleBoundary($moduleDir)` | the ONE boundary test of a module: it uses only what its `composer.json` declares, and its custom pages go through the gateway |
| `assertModuleUpdateCommandPublishesConfigs($command, $moduleDir, $moduleKey)` | the standard proof of `noerd:update-{module}` |
| `zzNormalizeSpaces($value)` | ICU spaces (U+00A0, U+202F) → plain spaces before asserting a formatted value |

`Noerd\Tests\` is the core's own unshipped suite — never reference it.

## 3. Recipes

**List** — rows, search, links:

```php
it('shows only the things of the current tenant', function (): void {
    Thing::factory()->count(3)->create(['tenant_id' => $this->tenantId]);
    Thing::factory()->count(2)->create(['tenant_id' => NoerdTenant::factory()->create()->id]);

    $this->get('/inventory/things')
        ->assertOk()
        ->assertInertia(fn(Assert $page) => $page
            ->component('inventory/ThingsList')
            ->has('list.rows', 3)
            ->where('list.rows.0.link.modal', true));
});
```

Useful props: `list.rows.{i}.id|link|cells|values`, `list.header.primary` (header actions),
`list.header.filters`, `list.header.tools`, `list.bulkActions`,
`list.pagination`. A picker: `?select=1` → `list.select`, `list.rows.0.values`.

**Form** — edit, new, the record to read, frame:

```php
$this->get("/inventory/things/{$thing->id}/edit")
    ->assertInertia(fn(Assert $page) => $page
        ->component('inventory/ThingDetail')
        ->where('detail.record.name', 'Widget')
        ->where('detail.urls.save', "/inventory/things/{$thing->id}"));

$this->get('/inventory/things/create')
    ->assertInertia(fn(Assert $page) => $page->where('detail.page.modelId', null));

$this->get("/inventory/things/{$thing->id}")          // show: the same form without inputs
    ->assertInertia(fn(Assert $page) => $page
        ->where('detail.page.readOnly', true)
        ->where('detail.page.canSave', false)
        ->where('detail.form.fields', [])
        ->where('detail.urls.save', null));

$this->get("/inventory/things/{$foreign->id}/edit")->assertNotFound();   // another tenant

$page = $this->get("/inventory/things/{$thing->id}/edit", zzThingFrameRead())->assertOk()->json();
expect($page['component'])->toBe('inventory/ThingDetail')
    ->and($page['props'])->not->toHaveKey('shell');    // a frame gets the page alone
```

Useful props: `detail.record`, `detail.version`, `detail.page.readOnly|canSave|canDelete|actions`,
`detail.form.tabs|panels|fields`, `detail.urls.save|destroy|index`.

**Save** — the form sends `record`; the controller redirects, and a frame is told the redirect:

```php
$this->post('/inventory/things', ['record' => validDetailPayload(Thing::class, ['name' => 'Widget'])])
    ->assertRedirect('/inventory/things/' . Thing::sole()->id . '/edit')
    ->assertSessionHas('inertia.flash_data.message', __('Saved'));

$this->put("/inventory/things/{$thing->id}", ['record' => ['name' => 'New']], zzThingFrame())
    ->assertOk()
    ->assertExactJson(['redirect' => "/inventory/things/{$thing->id}/edit", 'flash' => ['message' => __('Saved')], 'close' => false]);

$this->post('/inventory/things', ['record' => ['name' => '']], zzThingFrame())
    ->assertStatus(422)
    ->assertJsonValidationErrors(['name']);          // full page: ->assertSessionHasErrors(['name'])

$this->post('/inventory/things', ['record' => ['name' => 'A', 'tenant_id' => $other->id]], zzThingFrame());
expect(Thing::sole()->tenant_id)->toBe($this->tenantId);   // nothing the form does not show is written
```

In a frame `redirect` is where the controller redirects (`null` for a `back()`): a delete answers
`['redirect' => '/inventory/things', 'flash' => ['message' => __('Deleted')], 'close' => false]`. A stale `version`
answers 409 (`['conflict' => true]`), a delete the domain refuses 422 with `{message, conflict}` —
on a full page a redirect back with the reason in `inertia.flash_data.error`.

**Actions** — `POST /inventory/things/{id}/actions/{action}` (row menu, form button) and
`POST /inventory/things/bulk/{action}` with `['ids' => [...]]` (bulk) answer `{redirect, flash, close}` as
JSON (`postJson()`; `redirect` is `null` unless the handler redirects); an action nobody declares
is 404, a record of another tenant 404.
**Dialogs** — `GET` / `POST /inventory/things/{id}/dialogs/{dialog}` (`{base}.dialog`) and
`/inventory/things/dialogs/{dialog}` (`{base}.type-dialog`): the GET renders `noerd/Dialog`,
the POST runs it; a dialog that returns `then()` answers `{redirect: <next dialog>, close: false}`
and the next GET carries the answer once as `previous`.

**Mechanics of the YAML** — a made-up resource in a test namespace (its class, the list and detail
YAML written at runtime), added to the directory and routed like a module routes it — one line
naming its class; the page names follow the YAML (`zz::zz-things-list` → `zz/ZzThingsList`):

```php
use Tests\Fixtures\Resources\ZzThingResource;

beforeEach(function (): void {
    app(ResourceDirectory::class)->addNamespace('Tests\\Fixtures\\Resources');
    Route::middleware('noerd')->group(function (): void {
        Route::noerd('zz-things', ZzThingResource::class)->name('zz.things');
    });
    Route::getRoutes()->refreshNameLookups();
});
```

`fakeScreenLayout('{app}::things-list', [...])` replaces the YAML of a screen for one test, without a file.

**Resource and domain rules** — call the gateway with a context, or the domain service directly:
`app(ResourceGateway::class)->create('thing', ResourceContext::screen(), [...])`
(acts as the signed-in person) and assert the `ValidationException` / `ResourceRefusedException`.

**Custom page / dashboard** — `GET` and `assertInertia(fn($page) => $page->component('inventory/StockReport')->where('title', …))`, a custom page also with the URLs of `custom.tools` (a tool the person may not call is missing) and its tools on `{base}.tool` and MCP;
a dashboard renders the page named after its YAML (`inventory::inventory-dashboard` →
`inventory/InventoryDashboard`) with `dashboard.title` (the `title:` of the YAML) and
`dashboard.sections.{i}.cards.{j}` (`title`, `link`, `value`). A dashboard fixture needs its YAML —
`writeScreenYaml('zz::zz-overview-dashboard', ['apps' => ['ZZ']], 'dashboard')` (channels default
to `screen`) — and is routed by its class (`Route::noerd('zz-dashboard', ZzOverviewDashboard::class)`);
without the YAML it answers 404.

**Boundary and commands:**

```php
it('keeps its module boundary', fn() => assertModuleBoundary(dirname(__DIR__, 2)));

it('publishes the module configs', function (): void {
    assertModuleUpdateCommandPublishesConfigs('noerd:update-inventory', dirname(__DIR__, 2), 'inventory');
});
```

`assertModuleBoundary()` also fails on a custom page that goes around the gateway: a static Eloquent call on a
model (`Thing::find()`, `::where()`, `::create()` …), a `->save()` / `->delete()` or a query of the `DB` facade. Such
code belongs in the resource class or the domain service.

The install command runs against a throwaway base path (`$this->app->setBasePath(...)`, with a
`config/noerd.php` placed there) and asserts the `noerd_apps` row (UPPERCASE key) on top.

## 4. Factories

`definition()` yields a fully valid, persistable record: every column that can be required is
filled and deterministic (no `optional()` there). Relation FKs may default to null but must be
satisfiable via a state or `create([...])`. Sparse records are created explicitly where needed; a
factory `create()` outside a signed-in user passes `tenant_id`.

## 5. Running

- Host project: `php artisan test --compact app-modules/{module}/tests/Http/ThingPagesTest.php`
  (or `--filter=`). Run the smallest relevant subset, then `vendor/bin/pint --dirty --format agent`.
- Never run two suites at once against one shared MySQL test database. Package-only suites run on
  Testbench sqlite `:memory:`; never `vendor/bin/pest --parallel` in a host with Testbench installed.
- Tenant-scoped queries THROW without a tenant: an assertion outside a request uses
  `Model::query()->ofTenant($tenantId)` or `acrossTenants()`. Never set a global
  `TenantContextService` in a fixture — a test of a command, job or webhook proves that the code brings
  its own context.
- After assigning or removing a tenant app mid-test call `TenantHelper::clearCache()`.
- A module's own Testbench suite binds `Noerd\Testing\ModuleTestCase` with
  `protected array $moduleProviders = [...]` and requires `orchestra/testbench` itself; it sets
  `inertia.testing.ensure_pages_exist` to false, so a page name is asserted without its file.
- `Noerd\Testing\Concerns\CreatesSetupUser` (`createUserWithSetupAccess()`) for setup screens:
  `uses(TestCase::class, RefreshDatabase::class, CreatesSetupUser::class)`.

## Done when

- [ ] the test sits inside the module, is Pest, and asserts no current YAML content
- [ ] pages are tested over HTTP with `assertInertia()`; writes as a full page AND as a frame where it matters
- [ ] tenant isolation and the refusals of the domain are covered
- [ ] the factory produces a valid record by default
- [ ] the affected tests pass: `php artisan test --compact <file>`
