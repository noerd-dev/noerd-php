# Install & Update Commands

Every module ships two Artisan commands: `noerd:install-{module}` brings it into a project, and `noerd:update-{module}` brings
its published files up to date after a new version. `noerd:make-module` writes both for you.

You only state what is special about your module. This is the complete install command of the module `inventory`:

```php
namespace Acme\Inventory\Commands;

use Illuminate\Console\Command;
use Noerd\Commands\Concerns\HasModuleInstallation;

class InventoryInstallCommand extends Command
{
    use HasModuleInstallation;

    protected $signature = 'noerd:install-inventory';

    protected $description = 'Install the Inventory module';

    protected function getModuleName(): string
    {
        return 'Inventory';
    }

    protected function getModuleKey(): string
    {
        return 'inventory';
    }

    protected function getDefaultAppTitle(): string
    {
        return 'Inventory';
    }

    protected function getAppIcon(): string
    {
        return 'lucide:package';
    }

    protected function getAppRoute(): string
    {
        return 'inventory';
    }

    protected function getSourceDir(): string
    {
        return dirname(__DIR__, 2) . '/app-configs/inventory';
    }
}
```

The update command extends it and changes only its name:

```php
class InventoryUpdateCommand extends InventoryInstallCommand
{
    protected $signature = 'noerd:update-inventory';

    protected $description = 'Update the published files of the Inventory module';
}
```

Neither needs a `handle()` method, the trait brings it. It tells the two apart by the name: a command `noerd:update-…` updates.
Everything your install command declares holds for the update as well.

## Installing a Module

```bash
composer require acme/inventory
php artisan noerd:install-inventory
```

The command works through these steps and asks where it needs you:

1. It installs the modules this one requires, and noerd itself if that has not happened yet.
2. It asks for the title of the app.
3. It copies the YAML files and the navigation to `app-configs/{module}/`.
4. It registers the app and writes a migration that registers it on your other systems.
5. It asks which tenants get the app and writes a migration for that, too.
6. It runs the migrations.
7. It builds the frontend.

At the end it prints the address of the app. Commit the published files and the migrations. On a server you only run
`php artisan migrate`, see [Deployment](deployment.md).

If the app is registered already, the command updates its files and offers to assign it to further tenants.

### Without Questions

```bash
php artisan noerd:install-inventory --no-interaction --tenant=all --migrate --build
```

Without `--tenant` nobody gets the app, and the command prints how to assign it later. Without `--migrate` and `--build` it
leaves out these two steps.

## Updating a Module

```bash
composer update acme/inventory
php artisan migrate
php artisan noerd:update-inventory
npm run build
```

New files are copied. For a file that exists already the command asks whether to overwrite it, and keeps yours unless you say
so. It never replaces your `navigation.yml`.

`php artisan noerd:update-all` updates noerd and all modules in one go, see [Commands](commands.md#noerdupdate-all).

## Options

| Option | What it does |
|---|---|
| `--force` | Overwrites existing files without asking |
| `--migrate` | Runs the migrations without asking |
| `--build` | Builds the frontend without asking |
| `--tenant=` | Who gets the app: a tenant by id or name, or `all`. Repeatable |
| `--reset-navigation` | Replaces the navigation of the app with the one of the module |
| `--scaffold` | Used by `noerd:make-app`: installs without questions, except for the tenants |

An update runs neither migrations nor npm, so `--migrate`, `--build` and `--tenant` only matter for the install command.
A module without an app, such as `noerd:install-mcp`, knows fewer options. Add `--help` to see those of a command.

## Requiring Other Modules

Name the apps your module cannot work without, each with its install command:

```php
protected function getRequiredModules(): array
{
    return ['SALES' => 'noerd:install-sales'];
}
```

They are installed first, and every tenant that gets your app gets them, too. Require their packages in the `composer.json` of
the module as well.

To bring along further apps, or to keep one out of the app bar, override these two methods:

```php
protected function getRequiredAppKeys(): array
{
    return ['SALES', 'SHIPPING'];
}

protected function getHiddenRequiredAppKeys(): array
{
    return ['SHIPPING'];
}
```

`getRequiredAppKeys()` returns the apps a tenant gets together with yours, by default those of `getRequiredModules()`. A hidden app
works, but has no entry in the app bar.

## Publishing Files

The folders `lists`, `details`, `dialogs`, `settings`, `custom` and `dashboards` of your `app-configs/{module}/` are published
by themselves. Return a further folder from `getAdditionalSubdirectories()`:

```php
protected function getAdditionalSubdirectories(): array
{
    return ['imports'];
}
```

A config file is published with `getConfigFiles()`:

```php
protected function getConfigFiles(): array
{
    return ['inventory.php'];
}
```

It is read from `config/inventory.php` of the module. Write `['inventory.php' => 'stubs/inventory.php.stub']` for another
source. An update never overwrites a config file, but names keys that are missing.

Files in `app-configs/setup/` of the module go to the [setup](setup-collections.md) of the project, for example a setup
collection `app-configs/setup/collections/units.yml`.

For anything else, such as a disk in `config/filesystems.php`, override `publishModuleExtras()`. It runs before the migrations:

```php
protected function publishModuleExtras(bool $update): void
{
    // $update is true in the update command
}
```

## Steps of Your Own

`ensureModuleSetup()` runs after the migrations, on every install and every update. Use it for entries in files of the project
and for data the module needs:

```php
protected function ensureModuleSetup(): void
{
    $this->ensureSetupNavigation('Administration', [
        'title' => 'Warehouses',
        'route' => 'inventory.warehouses.index',
        'icon' => 'warehouse',
    ]);
}
```

Because it runs again and again, it must be safe to repeat, and it should ask nothing. If it writes to a table, check with
`Schema::hasTable()` that the migrations have run.

## Adding to Files of the Project

A module often wants to show something in a file that belongs to somebody else: a button on the form of another module, an
entry in the setup. These methods write it into the copy in the project. Call them in `ensureModuleSetup()`.

An example: the module `inventory` adds a tab, a field, a button and a tile to the form of a customer, and a column to the list.

```php
protected function ensureModuleSetup(): void
{
    $this->ensureDetailTabs('customer-detail', [
        ['number' => 3, 'label' => 'Inventory'],
    ]);

    $this->ensureDetailFields('customer-detail', [
        ['field' => 'warehouse_name', 'label' => 'Warehouse', 'type' => 'text', 'readOnly' => true, 'span' => 6, 'tab' => 3],
    ]);

    $this->ensureDetailActions('customer-detail', [
        ['label' => 'Reserve Items', 'icon' => 'package-check', 'dialog' => 'reserve_items'],
    ]);

    $this->ensureDetailRelations('customer-detail', [
        [
            'key' => 'reservations',
            'label' => 'Reservations',
            'icon' => 'package',
            'route' => 'inventory.reservations.index',
            'arguments' => ['customer_id' => '$modelId'],
        ],
    ]);

    $this->ensureListColumns('customers-list', [
        ['field' => 'warehouse_name', 'label' => 'Warehouse', 'width' => 10],
    ]);
}
```

The entries have the keys you know from the [form](detail-view.md) and the [list](list-view.md). A field like `warehouse_name`,
which the other module does not know, comes from a
[resource extension](extending.md#extending-a-resource-of-another-module).

| Method | Adds | Recognized by |
|---|---|---|
| `ensureDetailTabs($detail, $tabs)` | Tabs of a form | `label` |
| `ensureDetailFields($detail, $fields)` | Fields of a form | `field` |
| `ensureDetailActions($detail, $actions)` | Buttons of a form | `action`, `dialog` or `lookup` |
| `ensureDetailRelations($detail, $tiles)` | Relation tiles of a form | `key` |
| `ensureListColumns($list, $columns)` | Columns of a list | `field` |
| `ensureAppNavigation($app, $blockTitle, $entry)` | An entry in the navigation of another app | `route` |
| `ensureSetupNavigation($blockTitle, $entry)` | An entry in the setup | `route` |
| `ensureProfileNavigation($blockTitle, $entry)` | An entry in the profile of the person | `route` |
| `ensureQuickMenuButton($button)` | A button in the [quick menu](shell.md) | `key` |

An entry that exists is not added twice. An entry the project commented out stays out, so a project can refuse what your module
adds. If the file is missing, because the other module is not installed, the command only says so.

`$detail` and `$list` are the names of the YAML files without `.yml`. The methods for a navigation take the title of the block,
which is created when it is missing, and one entry:

```php
$this->ensureAppNavigation('sales', 'Stock', [
    'title' => 'Reservations',
    'route' => 'inventory.reservations.index',
    'icon' => 'package',
]);
```

The entry has the keys of every [navigation](navigation.md) entry, such as `icon`, `newRoute` or `showIfFeature`. A button of the
quick menu has `key`, `apps`, `policy` and `actions`:

```php
$this->ensureQuickMenuButton([
    'key' => 'inventory.scanner',
    'apps' => ['INVENTORY'],
]);
```

If the button exists, your apps are added to the ones it has.

## Modules Without an App

A module that only supports others, such as [noerd/mcp-php](mcp.md), has no app and no navigation. Its command uses
`InstallsNoerdModule` and names only the module:

```php
use Noerd\Commands\Concerns\InstallsNoerdModule;

class ScannerInstallCommand extends Command
{
    use InstallsNoerdModule;

    protected $signature = 'noerd:install-scanner';

    protected $description = 'Install the Scanner module';

    protected function getModuleName(): string
    {
        return 'Scanner';
    }

    protected function getAppConfigsDir(): ?string
    {
        return dirname(__DIR__, 2) . '/app-configs/scanner';
    }
}
```

Leave out `getAppConfigsDir()` when the module has no YAML files. `getConfigFiles()`, `publishModuleExtras()`,
`ensureModuleSetup()` and all methods of the table above work here, too. The command does not build the frontend: if your module
brings pages or fields, run `npm run build` afterwards.

## npm Runs Once at the End

A module may install several others, but the frontend is built only once, after the last of them. If npm fails, the command
names the line to run by hand and ends with an error. The module itself is installed by then.
