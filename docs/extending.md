# Extending Other Modules

A module can add to noerd and to other modules without changing them. A module for deliveries puts the last delivery on the
form of a customer, a module for memberships adds a bank mandate. The module that owns the customer knows nothing about it, and
when you remove the package, its additions are gone.

Most additions are registered in a method of the [service provider](creating-modules.md#the-service-provider):

```php
protected function resourceExtensions(): array
{
    return ['customer' => CustomerStockExtension::class];
}
```

This page shows how you extend a resource of another module, and which parts of noerd a module can replace. The table lists
everything else you can add, with the page that describes it.

| You want to add | Use | Described in |
|---|---|---|
| Fields and values of a record of another module | `resourceExtensions()` | [Below](#extending-a-resource-of-another-module) |
| Fields, buttons, tabs and tiles on its form, columns of its list | `ensureDetailFields()` and others | [Install & Update Commands](module-commands.md#adding-to-files-of-the-project) |
| A step for its records | An action or dialog whose `$resource` is the other resource | [Actions & Dialogs](actions.md) |
| A field type | `fieldTypes()` | [Custom Field Types](custom-fields.md#custom-field-types) |
| A field that picks one of your records | `relationFields()` | [Relation Fields](custom-fields.md#relation-fields) |
| Options of a select, by name | `picklists()` | [Picklists](custom-fields.md#picklists) |
| Settings | `settings()` | [Settings Pages](settings-page.md) |
| Buttons in the top bar, on the login page or in the header of a page | `ShellRegistry` | [Top Bar & Shell](shell.md#other-places-in-the-shell) |
| A switch for navigation entries | `features()` | [Navigation](navigation.md) |
| A form theme | `ThemeRegistryService` | [Themes](themes.md) |
| A kind of cell in a list | `ListCellRendererRegistryService` | [Your Own Cells](list-view.md#your-own-cells) |
| The columns of a table of positions | `PositionTableRegistryService` | [Detail View](detail-view.md) |
| Profiles and named permissions | `ProfileRegistryService`, `ActionPermissionRegistryService` | [Permissions](permissions.md) |
| Finer permissions | The gates `noerd.*` | [Authorization Gates](permissions.md#authorization-gates) |
| A reason why an account may not sign in | `SignInBlockerRegistryService` | [Users](users.md) |
| Tools for an assistant | `McpServerRegistryService` | [MCP](mcp.md#tools-of-your-own) |
| Checks of your own in `noerd:lint` | `LinterRegistryService` | [Commands](commands.md#noerdlint) |

## Extending a Resource of Another Module

Say the module `inventory` wants to show on each customer from which warehouse they are supplied, and when they last received
a delivery. Both fields do not exist in the module `sales`, which owns the customer.

An extension declares the fields:

```php
namespace Noerd\Inventory\Resources\Extensions;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Noerd\Inventory\Models\Delivery;
use Noerd\Resources\Field;
use Noerd\Resources\ResourceExtension;

final class CustomerStockExtension extends ResourceExtension
{
    public function fields(): array
    {
        return [
            Field::enum('custom_attributes.warehouse', ['north', 'south'])->nullable(),
            Field::datetime('last_delivery_at')->readOnly()->sortable(),
        ];
    }

    public function query(Builder $query): void
    {
        $query->addSelect(['last_delivery_at' => Delivery::query()
            ->select('delivered_at')
            ->whereColumn('inventory_deliveries.customer_id', 'customers.id')
            ->latest('delivered_at')
            ->limit(1)]);
    }

    public function order(Builder $query, string $field, string $direction): bool
    {
        if ($field !== 'last_delivery_at') {
            return false;
        }

        $query->orderBy('last_delivery_at', $direction);

        return true;
    }

    public function deletionBlocker(Model $record): ?string
    {
        return Delivery::query()->where('customer_id', $record->getKey())->exists()
            ? __('The customer has deliveries.')
            : null;
    }
}
```

Register it in the service provider under the key of the resource, `customer`, as shown at the top of this page. The fields now
belong to the type on every channel. To show them on the form and in the list, add them to the YAML with
[`ensureDetailFields()` and `ensureListColumns()`](module-commands.md#adding-to-files-of-the-project).

There are two kinds of fields:

- **A value people enter** is stored in the column `custom_attributes` of the record. Name it `custom_attributes.{key}`, and the
  resource saves it for you.
- **A value you compute** is `readOnly()`. Select it in `query()`, so that a list does not ask the database once per row. Add
  `sortable()` and `order()` if the list should sort by it.

All methods are optional:

| Method | What it does |
|---|---|
| `fields()` | The fields the extension adds. `Field` has a method for each type: `string`, `integer`, `number`, `boolean`, `date`, `datetime`, `enum`, `reference`, `object`, `map`, `list`, `file` and `mixed` |
| `values($record)` | The values of these fields. By default they are read from the record |
| `query($query)` | Extends every query of the type |
| `order($query, $field, $direction)` | Sorts by one of your fields. Return `true` when you did |
| `appliesTo()` | Whether the extension counts for the current tenant |
| `deletionBlocker($record)` | The reason why the record must not be deleted, or `null` |
| `saved($record, $data)` | Runs after the record was created or updated, in the same transaction. Store data in your own tables here |

### Only for Tenants With Your App

An extension counts for every tenant. If it makes sense only together with your app, ask for it:

```php
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdTenant;

public function appliesTo(): bool
{
    return NoerdTenant::query()
        ->find(TenantHelper::requireTenantId())
        ?->tenantApps
        ->contains(fn ($app): bool => $app->name === 'INVENTORY') ?? false;
}
```

### Extending Every Resource

The key `'*'` stands for all resources. Register a class that implements `Noerd\Resources\ResourceExtensionFactory`. For each
resource it returns the extension, or `null` when there is nothing to add:

```php
protected function resourceExtensions(): array
{
    return ['*' => StockExtensionFactory::class];
}
```

```php
use Noerd\Resources\Resource;
use Noerd\Resources\ResourceExtension;
use Noerd\Resources\ResourceExtensionFactory;

final class StockExtensionFactory implements ResourceExtensionFactory
{
    public function extensionFor(Resource $resource): ?ResourceExtension
    {
        return is_a($resource::model(), HasStock::class, true) ? new StockExtension : null;
    }
}
```

## Reacting to Events

noerd fires these events. Listen to them in `bootModule()` of your provider:

| Event in `Noerd\Events` | Fired when | Carries |
|---|---|---|
| `TenantCreated` | A tenant was created | `tenantId` |
| `TenantAppAssigned` | A tenant got an app | `tenantId`, `appName` |
| `TenantDeleting` | A tenant is about to be deleted. If your listener throws, nothing is deleted | `tenant` |
| `TenantMemberRemoved` | A person left a tenant | `tenantId`, `userId` |

```php
use Illuminate\Support\Facades\Event;
use Noerd\Events\TenantAppAssigned;

protected function bootModule(): void
{
    Event::listen(TenantAppAssigned::class, function (TenantAppAssigned $event): void {
        if ($event->appName === 'INVENTORY') {
            $this->app->make(WarehouseService::class)->createDefault($event->tenantId);
        }
    });
}
```

## Replacing a Part of noerd

noerd works with files, custom attributes and stored layouts through a contract. It brings a simple version of each, and a
module may bind a better one in `registerModule()`:

```php
use Noerd\Contracts\MediaResolverContract;

protected function registerModule(): void
{
    $this->app->singleton(MediaResolverContract::class, MediaResolverService::class);
}
```

Your binding wins, no matter which provider runs first. In your own code, always ask the container for the contract. Then it
works with and without the other module.

### MediaResolverContract

The contract stores the files of upload fields and knows their addresses. A media library binds its own version. Without one,
images are stored in the folder `uploads/` of the disk `public`, as JPEG, PNG, GIF or WebP of up to 10 MB.

| Method | Returns |
|---|---|
| `storeUploadedFile($file)` | What the field saves: the id in the library, or the address of the file. `null` when the file is refused |
| `getPreviewUrl($mediaId)` | A small image for a form or a list |
| `getImageUrl($mediaId, $variant)` | An image for visitors, reduced to a sensible size |
| `getRelativeUrl($mediaId)` | The original file |
| `file($mediaId)` | Its `name` and its `extension` in lower case |
| `exists($mediaId)` | Whether the person may use this file |
| `isImage($mediaId)` | Whether a browser can show it as an image |
| `isAvailable()` | Whether there is a library at all |
| `pickerUrl($kind)` | The page to pick a file from. While it returns an address, an image field offers to choose from the library |

### CustomAttributeDefinitionsContract

A module may let the administrators of a tenant define fields of their own for a model. This contract tells everybody else which
fields there are. Without such a module there are none.

```php
use Noerd\Contracts\CustomAttributeDefinitionsContract;

$fields = app(CustomAttributeDefinitionsContract::class)->fieldsFor(Customer::class);

foreach ($fields as $field) {
    $field->key;       // shelf_code
    $field->label;     // Shelf Code
    $field->type;      // text
    $field->rules();   // the Laravel rules of a new value
}
```

`fieldsFor()` returns the active fields of the current tenant as a list of `Noerd\Data\CustomAttributeField`. You need this only
when you write such values without a form, for example in an import. The [REST API](rest-api.md), [MCP](mcp.md) and
[resources called from PHP](using-resources.md) accept these fields already.

### Layout Overrides

A module may change lists and forms after their YAML was read, for example to apply the columns an administrator chose. Bind a
class that implements `LayoutOverridesContract`:

| Method | Returns |
|---|---|
| `apply(string $viewType, string $component, array $config, ?string $modelClass = null): array` | The changed YAML of the list (`list`), form or dialog (`detail`) |
| `listViews(string $component): array` | Further [views](list-view.md#multiple-list-views) of a list, as key and title |
| `filterListViews(string $component, array $views): array` | The views the person may see |

```php
use Noerd\Contracts\LayoutOverridesContract;

protected function registerModule(): void
{
    $this->app->singleton(LayoutOverridesContract::class, MyLayoutOverrides::class);
}
```

`apply()` runs for every list and form that is opened, so return `$config` unchanged as fast as you can
when there is nothing to do. Settings pages, dashboards and custom pages are not passed to it.
