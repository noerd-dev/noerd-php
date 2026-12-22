# Creating Modules

A module is a Composer package that brings one app, or one feature several apps share. It carries its own models,
resources, YAML files, pages, translations and tests, and you install it into any project that runs noerd.

You do not need one to build an app. An app that belongs to a single project lives in the project itself, see
[Create an App](make-app.md). Choose a module when you want to use the same app in more than one project.

This page builds a module `inventory` with a list of items.

## Scaffolding a Module

```bash
php artisan noerd:make-module inventory --vendor=acme --title="Inventory" --icon=package
```

The vendor starts the name of the package, `acme/inventory`, and the namespace, `Acme\Inventory`. Leave `--vendor` out and the
command suggests the vendor of your project.

The command creates the package in `app-modules/inventory/`: a service provider, an install and an update command, a
dashboard, a navigation, a route file, translations and two tests. [Directory Structure](structure.md#in-a-module) explains
each folder.

It also prepares your project, once:

- `composer.json` gets the path repository `app-modules/*` and requires `acme/inventory`.
- `phpunit.xml` gets a test suite `Modules`.
- `tests/Pest.php` loads the [test helpers](testing.md) of noerd.

Another folder than `app-modules` is set with `generators.modules_path` in `config/noerd.php`. Set
`generators.search_modules` to `true` there as well, so that the generators ask which module to write into.

> **Note:** `php artisan noerd:make-app --module` does the same and installs the module right away.

## Installing It

```bash
composer update acme/inventory
php artisan noerd:install-inventory
```

The install command publishes the YAML files into your project, registers the app `INVENTORY` and asks which tenants get it.
You find it at `/noerd/apps`. [Install & Update Commands](module-commands.md) describes what the command does and how you extend it.

Run `composer update acme/inventory` again whenever you change the `composer.json` of the module.

## The First Resource

Write the migration and the model into the module:

```php
// app-modules/inventory/database/migrations/0050_01_01_000001_create_inventory_items_table.php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('inventory_items')) {
            return;
        }

        Schema::create('inventory_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('noerd_tenants')->cascadeOnDelete();
            $table->string('name');
            $table->unsignedInteger('stock')->default(0);
            $table->json('custom_attributes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_items');
    }
};
```

```php
// app-modules/inventory/src/Models/Item.php
namespace Acme\Inventory\Models;

use Illuminate\Database\Eloquent\Model;
use Noerd\Traits\NoerdModel;

class Item extends Model
{
    use NoerdModel;

    protected $table = 'inventory_items';

    protected $guarded = [];
}
```

Then generate its list and its form:

```bash
php artisan migrate
php artisan noerd:make-resource Item --app=inventory
npm run build
```

Accept the navigation entry, and the app shows its first list. The command wrote the [resource](resources.md) class, the
list and detail YAML, two pages and one line in `routes/inventory-routes.php`:

```php
Route::middleware(['noerd'])->group(function (): void {
    Route::noerd('inventory', InventoryDashboard::class);
    Route::noerd('inventory/items', ItemResource::class);
});
```

[Pages & Routes](pages.md) explains the line. The other generators, such as `noerd:make-dialog` or `noerd:make-dashboard`,
take `--app=inventory` too, see [Scaffolding](commands.md#scaffolding).

The YAML files exist twice, in the module and in your project. A project shows its own copy. After you changed one of them,
change the other as well, see [Two copies of a YAML file](structure.md#two-copies-of-a-yaml-file).

## The Service Provider

The provider of a module extends `NoerdModuleServiceProvider` and names its key. That is enough to load everything that lies
in its usual place:

```php
namespace Acme\Inventory\Providers;

use Acme\Inventory\Commands\InventoryInstallCommand;
use Acme\Inventory\Commands\InventoryUpdateCommand;
use Acme\Inventory\Models\Item;
use Noerd\Data\RelationFieldDefinition;
use Noerd\Providers\NoerdModuleServiceProvider;

class InventoryServiceProvider extends NoerdModuleServiceProvider
{
    protected string $moduleKey = 'inventory';

    protected array $commands = [
        InventoryInstallCommand::class,
        InventoryUpdateCommand::class,
    ];

    protected function relationFields(): array
    {
        return [
            'itemRelation' => RelationFieldDefinition::model(
                listRoute: 'inventory.items.index',
                detailRoute: 'inventory.items.edit',
                modelClass: Item::class,
            ),
        ];
    }
}
```

The base class loads `database/migrations`, `resources/lang`, `resources/views` and `routes/{key}-routes.php` when they
exist, and finds the classes in `src/Resources`, `src/Actions`, `src/Dialogs`, `src/Lookups`, `src/Dashboards` and
`src/CustomPages`. Set these properties for more:

| Property | What it does |
|---|---|
| `$moduleKey` | The key of the module, such as `inventory`. Required |
| `$commands` | The Artisan commands of the module |
| `$configs` | Names of files in `config/` that are merged, such as `['inventory']`. `vendor:publish --tag=inventory-config` publishes them |
| `$seeders` | The [demo seeders](#demo-data) |
| `$resourceNamespace` | The namespace of the resources, when it is not the one next to `Providers` |

Whatever the module registers has a method of its own. Each returns an array and is optional:

| Method | Registers |
|---|---|
| `relationFields()` | [Relation field types](custom-fields.md#relation-fields) such as `itemRelation` |
| `fieldTypes()` | [Custom field types](custom-fields.md#custom-field-types) |
| `picklists()` | [Picklists](custom-fields.md#picklists), named lists of options |
| `settings()` | [Settings](settings-page.md), by their key |
| `resourceExtensions()` | What the module [adds to a resource of another module](extending.md#extending-a-resource-of-another-module) |
| `features()` | Named switches for `showIfFeature:` of a [navigation](navigation.md) entry: name and closure |
| `yamlKeys()` | YAML keys your own field types read, so that `noerd:lint` and your editor accept them |
| `routeFiles()` | Route files, when there is more than one |

```php
protected function features(): array
{
    return ['inventory.scanner' => fn (): bool => (bool) config('inventory.scanner')];
}

protected function yamlKeys(): array
{
    return [
        'field' => ['stars' => ['type' => 'integer', 'description' => 'The highest rating.']],
    ];
}
```

The keys of `yamlKeys()` are `field` or `column`, the values are written in JSON Schema.

Override `registerModule()` for container bindings and `bootModule()` for everything else, such as listeners and scheduled
commands:

```php
protected function bootModule(): void
{
    Event::listen(TenantAppAssigned::class, CreateDefaultWarehouse::class);
}
```

Both are `protected`. Leave `register()` and `boot()` to the base class.

## Migrations

The migrations of a module run in projects you do not know. A few habits keep them safe there:

- **One table per file**, with a name that starts with the key of the module, such as `inventory_items`.
- **Skip a table that exists.** `Schema::hasTable()` in the example above does that.
- **Every table with records of a tenant has a `tenant_id`.** The trait `NoerdModel` fills it, see [Tenants](tenants.md).
- **After the first release, only add.** A further migration adds a column that is nullable or has a default, or an index.
  Ask `Schema::hasColumn()` first. Do not rename or drop a column a project may already use.

Data the module cannot work without, such as default units, is written by a migration for the tenants that exist, and by a
listener on `Noerd\Events\TenantAppAssigned` for those that get the app later.

## Custom Attributes of a Project

Sooner or later one project needs a field nobody else needs. It does not belong into the module, and it needs no migration:
the column `custom_attributes` takes it.

Add the field to the copy of the detail YAML in the project:

```yaml
# app-configs/inventory/details/item-detail.yml (in the project)
fields:
  - field: name
    label: Name
    type: text
    required: true
  - field: custom_attributes.shelf_code
    label: Shelf Code
    type: text
```

The form saves the value into the JSON column and leaves its other keys alone. For the module this means: give each table a
nullable JSON column `custom_attributes`, as in the migration above. `NoerdModel` casts it to an array.

## Factories and Demo Data

A factory lies in `database/factories/`. `NoerdModel` finds it by its name, `ItemFactory` for `Item`:

```php
namespace Acme\Inventory\Database\Factories;

use Acme\Inventory\Models\Item;
use Illuminate\Database\Eloquent\Factories\Factory;
use Noerd\Models\NoerdTenant;
use Noerd\Traits\CreatesInItsTenant;

class ItemFactory extends Factory
{
    use CreatesInItsTenant;

    protected $model = Item::class;

    public function definition(): array
    {
        return [
            'tenant_id' => NoerdTenant::factory(),
            'name' => fake()->words(2, true),
            'stock' => fake()->numberBetween(0, 100),
        ];
    }
}
```

`CreatesInItsTenant` creates each record in the tenant it names, so the factory also works where nobody is signed in.

### Demo Data

A demo seeder fills an empty installation while you develop. It extends `TenantDemoSeeder`, names the app, and runs once for
each tenant that has the app:

```php
namespace Acme\Inventory\Database\Seeders;

use Acme\Inventory\Models\Item;
use Noerd\Database\Seeders\TenantDemoSeeder;

class ItemSeeder extends TenantDemoSeeder
{
    protected ?string $app = 'INVENTORY';

    public function seedTenant(int $tenantId): void
    {
        Item::factory()->count(20)->create(['tenant_id' => $tenantId]);
    }
}
```

Without `$app` it runs for every tenant. `$this->membersOf($tenantId)` returns the ids of the people of the tenant.

List the seeders in `$seeders` of the provider, in the order they need each other. The project runs the seeders of all its
modules from its own `DatabaseSeeder`, after the tenants exist:

```php
use Noerd\Services\DemoSeederRegistryService;

public function run(): void
{
    $this->call(app(DemoSeederRegistryService::class)->all());
}
```

The seeders of a module run after those of the modules it requires. An install command never runs them.

## Translations

The English text is the key, in PHP, in YAML and in a page. The module translates it in `resources/lang/`:

```json
{
    "Items": "Artikel",
    "New Item": "Neuer Artikel",
    "Shelf Code": "Regalplatz"
}
```

The scaffold brings `de.json`, `es.json` and `fr.json`, and a test that fails when a text of `de.json` is missing in the other
two. A project overrides a translation in its own `lang/de.json`. See [Languages](languages.md) for further languages.

## Pages, Icons and Field Types

`resources/js/noerd-module.ts` registers what the module brings to the frontend:

```ts
import type { NoerdModuleApi } from '@noerd/react/runtime'
import AppIcon from './icons/app'

export default function register(api: NoerdModuleApi) {
    api.pages.registerGlob(import.meta.glob('./pages/**/*.tsx'), { prefix: 'inventory' })
    api.fields.registerGlob(import.meta.glob('./fields/**/*.tsx'), { prefix: 'inventory' })
    api.icons.register('inventory::icons.app', AppIcon)
}
```

The first two lines come with the scaffold. A page `pages/ItemsList.tsx` then has the name `inventory/ItemsList`, and a field
`fields/rating.tsx` the name `inventory::rating`. You need the third line only for an icon of your own. In all other cases name a
Lucide icon, such as `lucide:package`.

## Working with Other Modules

A module that uses classes of another module requires it in its `composer.json` and names it in
[`getRequiredModules()`](module-commands.md#requiring-other-modules) of its install command. Without that it must not touch
the other one. The test `ModuleBoundaryTest` of the scaffold checks this, see
[Module boundaries](testing.md#module-boundaries).

[Extending Other Modules](extending.md) shows how a module adds fields, buttons and tiles to a screen of another one.

## Helpers for Module Code

| Helper | What you use it for |
|---|---|
| `TenantHelper::requireTenantId()`, `::currentTenantId()` | The tenant the code runs in, see [Tenants](tenants.md) |
| `NoerdAuth::user()`, `::id()` | The signed-in person, see [Authentication](auth.md#the-noerdauth-helper) |
| `AccessHelper` | Whether that person may do something, see [Permissions](permissions.md) |
| `CurrencyHelper`, `FormatHelper` | Amounts, numbers and dates, see [Currency, Numbers & Dates](formatting.md) |
| `SetupCollectionService` | Entries of a [setup collection](setup-collections.md) |
| `RoutePrefix::path('setup')` | The address of a page below `/noerd`, see [Pages & Routes](pages.md) |
| `Tenancy::multiple()` | Whether the installation shows tenants at all |
| `HtmlSanitizer::sanitize($html)` | Removes everything dangerous from HTML a person wrote |
| `SchemaColumnCache::hasColumn($table, $column)` | Whether a table has a column, without asking the database twice |
| `RequestStateService::bucket('inventory.stock')` | An array that lives for one request or job, for values you compute only once |

All of them are in `Noerd\Helpers`, except `SetupCollectionService` and `RequestStateService` in `Noerd\Services`. The bucket
is returned by reference:

```php
$stock = &RequestStateService::bucket('inventory.stock');

return $stock[$itemId] ??= $this->countStock($itemId);
```

## Guidelines for Coding Assistants

The scaffold contains `resources/boost/guidelines/core.blade.php` and an `AGENTS.md`. Describe your module there, and a coding
assistant in a project that installs it knows how it works. See [Coding Assistants](coding-assistants.md).
