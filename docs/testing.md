# Testing

A screen of noerd is a page with an address, so you test it like any page of a Laravel application: you send a request and look
at the answer. noerd brings a few [Pest](https://pestphp.com) helpers for what every test needs, above all a signed-in person in
a tenant that has your app.

```php
use App\Models\Customer;
use Inertia\Testing\AssertableInertia as Assert;

it('lists the customers', function (): void {
    $user = actingAsNoerdUserForApp('SALES');
    Customer::factory()->count(3)->create(['tenant_id' => $user->selected_tenant_id]);

    $this->get(route('sales.customers.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('sales/CustomersList')
            ->has('list.rows', 3));
});
```

## Setup

Load the helpers in `tests/Pest.php` of your project:

```php
use Illuminate\Foundation\Testing\RefreshDatabase;
use Noerd\Testing\HelperLoader;
use Tests\TestCase;

HelperLoader::load();

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');
```

`noerd:make-module` adds the line with `HelperLoader` for you.

If your tests run before the frontend was built, for example on a CI server, switch Vite off in `tests/TestCase.php`:

```php
protected function setUp(): void
{
    parent::setUp();

    $this->withoutVite();
}
```

### Tests of a Module

The tests of a module lie in the module and run in the project:

```bash
php artisan test app-modules/inventory/tests
```

`tests/Pest.php` binds the test case only for the tests of the project, so each test file of a module names it itself:

```php
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);
```

## The Signed-In Person

`actingAsNoerdUserForApp('SALES')` creates a tenant, assigns the app `SALES` to it, creates a user in this tenant and signs them
in. Most test files need it in `beforeEach()`:

```php
beforeEach(function (): void {
    $this->user = actingAsNoerdUserForApp('SALES');
    $this->tenantId = $this->user->selected_tenant_id;
});
```

`createNoerdUserForApp('SALES')` does the same without signing in. Both take a [profile](permissions.md#profiles) as well:

```php
use Noerd\Enums\Profile;

$admin = actingAsNoerdUserForApp('SALES', profile: Profile::Admin);
```

If a screen needs a second app, assign it: `$tenant->assignApp(ensureTenantApp('MEDIA'))`. When you do that after the first
request of a test, call `TenantHelper::clearCache()`. The tenant is remembered with its apps.

## Testing a List

The rows are in the prop `list.rows`. The query of the address searches, filters and sorts, as in the browser:

```php
it('searches by name', function (): void {
    Customer::factory()->create(['tenant_id' => $this->tenantId, 'name' => 'Ada']);
    Customer::factory()->create(['tenant_id' => $this->tenantId, 'name' => 'Grace']);

    $this->get(route('sales.customers.index', ['search' => 'Ada']))
        ->assertInertia(fn (Assert $page) => $page->has('list.rows', 1));
});
```

[The State of a List](list-filters.md#the-state-of-a-list) describes the keys of the query.

## Testing a Form

A form shows its record in the prop `detail.record`, and it sends its values as `record`:

```php
it('shows a customer', function (): void {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenantId, 'name' => 'Ada']);

    $this->get(route('sales.customers.edit', $customer->id))
        ->assertInertia(fn (Assert $page) => $page
            ->component('sales/CustomerDetail')
            ->where('detail.record.name', 'Ada'));
});

it('creates a customer', function (): void {
    $this->post(route('sales.customers.store'), ['record' => validDetailPayload(Customer::class, ['name' => 'Ada'])])
        ->assertRedirect(route('sales.customers.edit', Customer::sole()->id));

    expect(Customer::sole()->name)->toBe('Ada');
});

it('requires a name', function (): void {
    $this->post(route('sales.customers.store'), ['record' => ['name' => '']])
        ->assertSessionHasErrors(['name']);
});

it('changes a customer', function (): void {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenantId]);

    $this->put(route('sales.customers.update', $customer->id), ['record' => ['name' => 'Grace']])
        ->assertRedirect();

    expect($customer->refresh()->name)->toBe('Grace');
});

it('deletes a customer', function (): void {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenantId]);

    $this->delete(route('sales.customers.destroy', $customer->id))
        ->assertRedirect(route('sales.customers.index'));
});
```

`validDetailPayload()` builds a complete record from the factory of the model. You only name the values your test is about.
All route names of a resource are listed in [Pages & Routes](pages.md).

## Testing a Write From a Modal

A form usually opens in a [modal](modal.md). The request is the same, but three headers tell noerd where it comes from, and the
answer is JSON instead of a redirect:

```php
const MODAL = [
    'X-Noerd-Frame' => 'modal',
    'Accept' => 'application/json',
    'X-Requested-With' => 'XMLHttpRequest',
];

it('answers a modal with JSON', function (): void {
    $this->post(route('sales.customers.store'), ['record' => ['name' => 'Ada']], MODAL)
        ->assertOk()
        ->assertExactJson([
            'redirect' => route('sales.customers.edit', Customer::sole()->id, absolute: false),
            'flash' => ['message' => __('Saved')],
            'close' => false,
        ]);
});

it('reports a missing name', function (): void {
    $this->post(route('sales.customers.store'), ['record' => ['name' => '']], MODAL)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name']);
});
```

| Status | Meaning |
|---|---|
| 200 | The write succeeded |
| 403 | The person may not do this |
| 404 | The record does not exist in this tenant |
| 409 | Somebody else changed the record in the meantime. Only when the request sends the `version` the form was loaded with |
| 422 | Invalid values, under `errors`, or a refusal with a reason, under `message` |

## Testing Who May Do What

Two tests are worth writing for every screen. The first proves that a person cannot reach the records of another tenant:

```php
use Noerd\Models\NoerdTenant;

it('does not show a customer of another tenant', function (): void {
    $other = NoerdTenant::factory()->create();
    $customer = Customer::factory()->create(['tenant_id' => $other->id]);

    $this->get(route('sales.customers.edit', $customer->id))->assertNotFound();
});
```

The factory needs the trait `CreatesInItsTenant` for this, see [Factories](#factories).

The second proves that a missing permission is respected. Both profiles of noerd may do everything, so
`allowOnlyReading()` takes the right to write away from everybody for the rest of the test:

```php
it('refuses a person who may only read', function (): void {
    allowOnlyReading();

    $this->post(route('sales.customers.store'), ['record' => ['name' => 'Ada']])->assertForbidden();
});
```

## Testing Actions and Dialogs

An [action](actions.md) runs with a `POST`. For the ticked rows of a list, send their ids to the `bulk` route:

```php
it('closes a customer', function (): void {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenantId]);

    $this->post(route('sales.customers.action', ['modelId' => $customer->id, 'action' => 'close_customer']), [], MODAL)
        ->assertOk();

    expect($customer->refresh()->status)->toBe('closed');
});

it('closes the ticked customers', function (): void {
    $customers = Customer::factory()->count(2)->create(['tenant_id' => $this->tenantId]);

    $this->post(route('sales.customers.bulk', ['action' => 'close_customer']), ['ids' => $customers->modelKeys()], MODAL)
        ->assertOk();
});
```

A dialog has one address for its form and for sending it. It takes its values as `record`, like a form:

```php
it('asks for a reason', function (): void {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenantId]);
    $dialog = route('sales.customers.dialog', ['modelId' => $customer->id, 'dialog' => 'block_customer']);

    $this->get($dialog)->assertInertia(fn (Assert $page) => $page->component('noerd/Dialog'));

    $this->post($dialog, ['record' => ['reason' => '']], MODAL)->assertJsonValidationErrors(['reason']);

    $this->post($dialog, ['record' => ['reason' => 'Unpaid invoices']], MODAL)
        ->assertOk()
        ->assertJsonPath('close', true);
});
```

A dialog for ticked rows, or without a record, has the route `sales.customers.type-dialog`. Pass the rows as `ids`.

## Testing a Custom Page

What a [custom page](custom-pages.md) shows are its props. Its tools have the route `{page}.tool`:

```php
it('adds a note', function (): void {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenantId]);

    $this->get(route('sales.customers.file', $customer->id))
        ->assertInertia(fn (Assert $page) => $page
            ->component('sales/CustomerFile')
            ->has('custom.tools.addNote'));

    $this->postJson(route('sales.customers.file.tool', ['modelId' => $customer->id, 'tool' => 'add_note']), ['note' => 'Called back'])
        ->assertOk()
        ->assertJsonPath('flash.message', __('Note added.'));
});
```

A read-only tool is called with `getJson()` and returns its answer under `data`.

## Testing REST, MCP and PHP

The channels share the rules of the resource, so you do not need to test each rule again for each of them. To test a resource
without a page, call it from PHP as the signed-in person:

```php
use App\Resources\CustomerResource;

it('creates a customer from code', function (): void {
    $customer = CustomerResource::create(['name' => 'Ada']);

    expect($customer->name)->toBe('Ada');
});
```

[Using Resources in Code](using-resources.md) describes these methods, [REST API](rest-api.md) the addresses and tokens for a
test over HTTP, and [MCP](mcp.md) the tools.

## Factories

A factory of a model with records of a tenant uses `CreatesInItsTenant`. It creates each record in the tenant it names, also when
the test is signed in to another one:

```php
namespace Database\Factories;

use App\Models\Customer;
use Illuminate\Database\Eloquent\Factories\Factory;
use Noerd\Models\NoerdTenant;
use Noerd\Traits\CreatesInItsTenant;

class CustomerFactory extends Factory
{
    use CreatesInItsTenant;

    protected $model = Customer::class;

    public function definition(): array
    {
        return [
            'tenant_id' => NoerdTenant::factory(),
            'name' => fake()->name(),
            'email' => fake()->safeEmail(),
        ];
    }
}
```

Fill every column that is required in the form, otherwise `validDetailPayload()` returns an incomplete record. Without a factory,
run your code in the other tenant with `inTenant()`:

```php
$customer = inTenant($other, fn () => Customer::create(['name' => 'Ada']));
```

noerd ships factories for its own models:

| Model | States |
|---|---|
| `NoerdUser` | `adminUser()`, `superAdmin()`, `withExampleTenant()`, `withSelectedApp($app)`, `unverified()` |
| `NoerdTenant` | `withApp($app)` |
| `NoerdApp` | `inactive()` |
| `NoerdSettings`, `NoerdLanguage`, `NoerdCollection`, `NoerdLogin`, `NoerdUserSetting` | None |

## Testing With a YAML of Your Own

Titles, columns and required fields are configuration, and somebody will change them. A test should not fail because of that.
Do not check what is written in a YAML file, check what a setting does. `fakeScreenLayout()` replaces keys of a list or form for
one test:

```php
it('refuses a customer without a phone number while the form requires it', function (): void {
    fakeScreenLayout('sales::customer-detail', [
        'fields' => [
            ['field' => 'name', 'label' => 'Name', 'type' => 'text'],
            ['field' => 'phone', 'label' => 'Phone', 'type' => 'text', 'required' => true],
        ],
    ]);

    $this->post(route('sales.customers.store'), ['record' => ['name' => 'Ada']])
        ->assertSessionHasErrors(['phone']);
});
```

Pass a closure to change the current keys instead: `fn (array $layout): array => [...$layout, 'readOnly' => true]`.

`writeScreenYaml()` writes a whole file, for a screen that exists only in the test. The third argument is the kind: `list`
(the default), `detail`, `dialog`, `settings` or `dashboard`.

```php
writeScreenYaml('sales::zz-notes-list', [
    'title' => 'Notes',
    'apps' => ['SALES'],
    'columns' => [['field' => 'name', 'label' => 'Name']],
]);
```

It opens all channels, and for every member when you name neither `apps` nor `access`.

> **Note:** The tests do not read the `app-configs` folder of your project directly. They use a fresh copy: for an app of a module
> the files the module ships, for an app of the project your own. What you changed in the YAML of a module, or what one module
> [added to the form of another](module-commands.md#adding-to-files-of-the-project), is not in it.

To test a class that exists only in the test suite, give it a route in the test:

```php
use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    Route::middleware('noerd')->group(fn () => Route::noerd('zz-notes', ZzNoteResource::class)->name('zz.notes'));
    Route::getRoutes()->refreshNameLookups();
});
```

## Module Boundaries

A module must not use another module it does not require. Otherwise it breaks in a project where the other one is missing. The
test that checks this comes with `noerd:make-module`:

```php
it('keeps its module boundary', function (): void {
    assertModuleBoundary(dirname(__DIR__, 2));
});
```

It fails when a class of another module appears anywhere in your module without an entry in `require` or `require-dev` of its
`composer.json`. It also checks that classes in `src/Services` are named `…Service`, that classes in `src/Helpers` are static,
and that custom pages write through a [resource](using-resources.md) or a service.

Exceptions stand in the `composer.json` of the module:

```json
"extra": {
    "noerd": {
        "boundary": {
            "forbidden": ["Acme\\Purchasing\\"],
            "allowed": {
                "acme/media": "Only used while the media library is installed"
            }
        }
    }
}
```

`allowed` names packages you may use without requiring them, each with the reason. `forbidden` names namespaces or packages that
must never appear, not even as a requirement.

## Install and Update Commands

One helper tests the update command of a module. It runs the command in an empty folder, checks that every YAML file arrives, and
that `--force` restores a changed one:

```php
it('publishes its files', function (): void {
    assertModuleUpdateCommandPublishesConfigs('noerd:update-inventory', dirname(__DIR__, 2), 'inventory');
});
```

If a test runs an install command that assigns the app to tenants, the command writes a migration into your project. Delete it
again:

```php
afterEach(fn () => forgetWrittenProvisioningMigrations());
```

> **Warning:** `vendor:publish` always writes into the real project, even when a test has changed the base path. Do not test a
> command with `--force` that calls it.

## Running Tests in Parallel

```bash
php artisan test --parallel
```

Every process gets a database of its own. Use this command and not `vendor/bin/pest --parallel`: if Orchestra Testbench is
installed in the project, all processes of the latter share one database.

## A Module's Own Testbench Suite

A module can also run its tests alone, without a project around it, for example in its own CI. Require `orchestra/testbench` in
`require-dev` of the module and create a test case with the providers it needs:

```php
namespace Noerd\Inventory\Tests;

use Noerd\Inventory\Providers\InventoryServiceProvider;
use Noerd\Testing\ModuleTestCase;

abstract class TestCase extends ModuleTestCase
{
    protected array $moduleProviders = [InventoryServiceProvider::class];
}
```

Name this class in `uses()` of each test file and run `vendor/bin/pest` in the folder of the module. The helpers are loaded
already. If the module requires others, add their providers.

## Helpers

| Helper | What it does |
|---|---|
| `actingAsNoerdUserForApp($app, $tenantAttributes, $profile, $appAttributes)` | Creates a person in a new tenant with the app and signs them in |
| `createNoerdUserForApp(…)` | The same without signing in |
| `ensureTenantApp($app)` | Returns the app, and creates it if it is missing |
| `inTenant($tenant, $callback)` | Runs the callback in a tenant |
| `allowOnlyReading()` | Refuses every write and every named action |
| `addTenantLanguage($tenantId, 'de')` | Adds a language to a tenant |
| `validDetailPayload(Customer::class, $overrides)` | A complete record for a form, from the factory |
| `extractRequiredLayoutFields($fields)` | The names of the required fields of a layout |
| `fakeScreenLayout($name, $layout)` | Replaces keys of a list or form for one test |
| `writeScreenYaml($name, $config, $kind)` | Writes the YAML of a screen from an array |
| `putScreenYaml($path, $yaml)` | Writes the YAML of a screen from text, for example of a custom page |
| `appConfigsPath('sales/lists')` | The path of the copy of `app-configs` the tests read |
| `assertModuleBoundary($moduleDir)` | Checks the [boundary of a module](#module-boundaries) |
| `assertTranslationsComplete($moduleDir)` | Checks that `es.json` and `fr.json` have every text of `de.json` |
| `assertModuleUpdateCommandPublishesConfigs(…)` | Checks the [update command](#install-and-update-commands) of a module |
| `forgetWrittenProvisioningMigrations()` | Deletes the migrations a command wrote during the test |
| `zzNormalizeSpaces($text)` | Turns the special spaces of formatted amounts into plain ones |

The parts of `assertModuleBoundary()` can be called alone: `assertModuleDependenciesDeclared()`,
`assertModuleDoesNotReference()`, `assertServicesAreNamedService()`, `assertHelpersAreStatic()` and
`assertCustomPagesUseGateway()`.

`Noerd\Testing\Concerns\CreatesSetupUser` is a trait with one method: `createUserWithSetupAccess()` creates an administrator
who may open the setup, and returns `user` and `tenant`.
