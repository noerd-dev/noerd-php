# Pages & Routes

Every screen of noerd is a page with its own address: a list, a form, a dashboard, the settings of an app. You write no
controllers for them. One line in your routes names a class, and noerd registers all addresses that belong to it:

```php
// routes/web.php
use App\Resources\CustomerResource;
use Illuminate\Support\Facades\Route;

Route::middleware(['noerd'])->group(function (): void {
    Route::noerd('sales/customers', CustomerResource::class);
});
```

This gives you the list at `/sales/customers`, the form of a new customer at `/sales/customers/create` and everything else
the two pages need. The middleware group `noerd` lets in signed-in people only. Who of them may use a page stands in
[its YAML](access.md).

## One Route Line per Class

`Route::noerd()` takes an address and one of these classes. The generators write the line for you:

| Class | Generator | Routes |
|---|---|---|
| A [resource](resources.md) | `noerd:make-resource` | The list and the form, see [below](#a-resource-in-one-route-line) |
| A [dashboard](dashboards.md) | `noerd:make-dashboard` | `sales` |
| The model or class of [settings](settings-page.md) | `noerd:make-settings` | `sales.settings`, and `sales.settings.update` for saving |
| A [custom page](custom-pages.md) | `noerd:make-custom-page` | `sales.sales-report`, and `sales.sales-report.tool` for its tools |
| A [dialog without a resource](actions.md#a-dialog-without-a-resource) | `noerd:make-dialog` | `sales.import`, and `sales.import.store` for sending it |

```php
use App\CustomPages\SalesReport;
use App\Dashboards\SalesDashboard;
use App\Models\SalesSettings;
use App\Resources\CustomerResource;
use App\Resources\InvoiceResource;

Route::middleware(['noerd'])->group(function (): void {
    Route::noerd('sales', SalesDashboard::class);
    Route::noerd('sales/customers', CustomerResource::class);
    Route::noerd('sales/invoices', InvoiceResource::class);
    Route::noerd('sales/sales-report', SalesReport::class);
    Route::noerd('sales/settings', SalesSettings::class);
});
```

An action, a lookup or a dialog of a resource needs no line. It uses the routes of its resource.

### Route Names

The names follow the address, with dots instead of slashes: `sales/customers` becomes `sales.customers.index`,
`sales.customers.edit` and so on. Parameters are left out, so `sales/customers/{modelId}/file` becomes
`sales.customers.file`. If you want another name, set it:

```php
Route::noerd('sales/customers', CustomerResource::class)->name('customers');
```

The routes are now called `customers.index`, `customers.edit` and so on. If the route group has a name prefix (`as`), it
comes first.

The record is always called `{modelId}`. For a model with an ordinary id it accepts digits only, otherwise also letters, for
example of a UUID.

## A Resource in One Route Line

`Route::noerd('sales/customers', CustomerResource::class)` registers these routes:

| Name | Request | What it does |
|---|---|---|
| `sales.customers.index` | `GET /sales/customers` | Shows the list |
| `sales.customers.create` | `GET /sales/customers/create` | Shows the form of a new record |
| `sales.customers.store` | `POST /sales/customers` | Creates a record |
| `sales.customers.show` | `GET /sales/customers/{modelId}` | Shows the record to read |
| `sales.customers.edit` | `GET /sales/customers/{modelId}/edit` | Shows the form of the record |
| `sales.customers.update` | `PUT /sales/customers/{modelId}` | Changes the record |
| `sales.customers.destroy` | `DELETE /sales/customers/{modelId}` | Deletes the record |

The buttons, menus and steps of the two pages use a few more. You rarely name them yourself:

| Name | Request | What it does |
|---|---|---|
| `.action` | `POST …/{modelId}/actions/{action}` | Runs an action on a record |
| `.dialog`, `.dialog.store` | `GET`, `POST …/{modelId}/dialogs/{dialog}` | Shows and sends a dialog for a record |
| `.lookup` | `GET …/{modelId}/lookups/{lookup}` | Answers a lookup for a record |
| `.bulk` | `POST …/bulk/{action}` | Runs an action on the ticked records, or one without a record |
| `.type-dialog`, `.type-dialog.store` | `GET`, `POST …/dialogs/{dialog}` | Shows and sends a dialog for the ticked records, or one without a record |
| `.type-lookup` | `GET …/lookups/{lookup}` | Answers a lookup without a record |
| `.changed` | `POST …/changed` | Answers what a form fills in after a field changed |
| `.reorder` | `POST …/reorder` | Stores the order of rows moved by hand |

A resource without a list or without a form gets only the routes of the other one.

`php artisan route:list --name=sales.customers` shows what is registered, and `php artisan noerd:channels` shows what people
and clients can do with it.

### Leaving Routes Out

If a record should not be created or changed on the screen, leave out the routes for it. `except()` and `only()` take the
names without the base:

```php
// Customers come from another system. Nobody creates them here.
Route::noerd('sales/customers', CustomerResource::class)->except(['create', 'store']);

// A log: a list and the entries to read.
Route::noerd('sales/mails', MailResource::class)
    ->except(['create', 'store', 'edit', 'update', 'destroy', 'changed']);
```

The buttons that would lead there disappear as well.

> **Note:** This closes the pages only. An assistant or the REST API can still create a customer if their channel is open. To
> rule out an operation everywhere, use [`operations` in the resource](resources.md#keys-of-contract).

### Middleware and Constraints

What you add to the line applies to all its routes:

```php
Route::noerd('sales/customers', CustomerResource::class)->middleware('throttle:60,1');
```

`middleware()`, `withoutMiddleware()`, `can()`, `where()` with its variants such as `whereUuid()`, `scopeBindings()` and
`withoutScopedBindings()` are available. Any other method throws an exception, so a typo does not go unnoticed.

## Linking to a Page

In YAML you name the route, never the address. That works in the navigation, in buttons, in the rows of a list and in the
tabs of a form:

```yaml
# app-configs/sales/navigation.yml
- title: Customers
  route: sales.customers.index
  icon: users
  newRoute: sales.customers.create
```

`newRoute:` is the plus next to the entry. In PHP you use Laravel's `route()`:

```php
route('sales.customers.edit', ['modelId' => $customer->id]);
```

Whether a link opens as a page or above the current one is explained in [Modals](modal.md).

A record of another tenant answers 404, even if the person belongs to that tenant too. To lead them there, send `tenant` and
the `path` of the page as a `POST` to the route `noerd.tenants.switch-and-open`. It selects the tenant and opens the page.

## The Pages

Behind every address is a small React file. The generator writes it, and most of the time you never open it:

```tsx
// resources/js/noerd/pages/sales/CustomersList.tsx
import NoerdList from '@noerd/react/components/list/NoerdList'
import type { ListData } from '@noerd/react/components/list/types'

export default function CustomersList({ list }: { list: ListData }) {
    return <NoerdList list={list} />
}
```

Its name comes from the YAML file:

| YAML | Page |
|---|---|
| `sales/lists/customers-list.yml` | `sales/CustomersList` |
| `sales/details/customer-detail.yml` | `sales/CustomerDetail` |
| `sales/dashboards/sales-dashboard.yml` | `sales/SalesDashboard` |
| `sales/settings/sales-settings.yml` | `sales/SalesSettings` |
| `sales/custom/sales-report.yml` | `sales/SalesReport` |

In your project the files are in `resources/js/noerd/pages/{app}/`. A module keeps them in `resources/js/pages/` and
registers the folder in its `noerd-module.ts`:

```ts
api.pages.registerGlob(import.meta.glob('./pages/**/*.tsx'), { prefix: 'sales' })
```

**To change a page**, edit the file. [`<NoerdList>`](list-view.md#adjusting-the-page) and
[`<NoerdDetail>`](detail-view.md#adjusting-the-page) have props to replace or add single parts, so everything else keeps
working.

**To replace a page of a module**, create a file with the same name in your project. For the list of the sales module, that
is `resources/js/noerd/pages/sales/CustomersList.tsx`. Your file wins.

**To do without a page**, delete the file. noerd then draws the YAML with a general page. This works for lists, forms,
settings and dashboards. Only a custom page needs its file, because nothing else knows what it looks like.

Run `npm run build` after a change, see [Frontend](frontend.md).

### More Data for a Page

If your page shows something that is not in the YAML, the resource class can pass it along. `listProps()` adds props to the
list, `detailProps()` to the form:

```php
use Illuminate\Database\Eloquent\Model;

public function detailProps(?Model $record, array $query, bool $readOnly = false): array
{
    return [
        'openTotal' => $record === null ? 0 : (float) $record->invoices()->where('status', 'open')->sum('total'),
    ];
}
```

```tsx
// resources/js/noerd/pages/sales/CustomerDetail.tsx
import NoerdDetail from '@noerd/react/components/detail/NoerdDetail'
import type { DetailData } from '@noerd/react/components/detail/types'
import { useFormat } from '@noerd/react/hooks'

export default function CustomerDetail({ detail, openTotal }: { detail: DetailData; openTotal: number }) {
    const { money } = useFormat()

    return (
        <NoerdDetail detail={detail}>
            <p>Open invoices: {money(openTotal)}</p>
        </NoerdDetail>
    )
}
```

`$record` is `null` for a new record, `$query` holds the parameters of the address, and `$readOnly` is true on the page to
read. These props exist on the screen only.

## Reading and Editing a Record

A record has two pages. `sales.customers.edit` is its form. `sales.customers.show` shows the same tabs and fields as text,
without inputs and without a way to save. Both use the same YAML, so there is nothing to write for the second one.

A list opens the form when somebody clicks a row. Set [`openRecord:`](list-view.md#opening-records) to `as: show` if people
should read first.

## Pages Tied to a Parent Record

The invoices of one customer have the address `/sales/invoices?customer_id=5`. The list shows only these invoices, and every
link on the page carries the customer along: a new invoice belongs to customer 5 without anybody choosing one.

This takes a `scopes:` entry in the YAML. See [Lists of One Parent Record](list-view.md#lists-of-one-parent-record) for the
list and [Scoped Forms](detail-view.md#scoped-forms) for the form.

## A Page of Your Own

If neither a list nor a form fits, for example for a report or a planning board, build a [custom page](custom-pages.md). It
gets a route line like all others, and its methods are available to assistants too.

You can still write an ordinary controller, for example for a page of another part of your application:

```php
use App\Http\Controllers\PriceListController;

Route::middleware(['noerd', 'noerd.app:sales'])->group(function (): void {
    Route::get('sales/price-list', PriceListController::class)->name('sales.price-list');
});
```

```php
use Inertia\Inertia;

return Inertia::render('sales/PriceList', ['prices' => $prices]);
```

The page is `resources/js/noerd/pages/sales/PriceList.tsx`. Because it has no YAML, you say in the route who may open it, see
[Routes of Your Own](access.md#routes-of-your-own).

## Testing

A page is tested with a request, like any Inertia page:

```php
use Inertia\Testing\AssertableInertia as Assert;

it('lists the customers', function (): void {
    actingAsNoerdUserForApp('SALES');
    Customer::factory()->create(['name' => 'Ada Lovelace']);

    $this->get(route('sales.customers.index'))->assertInertia(fn (Assert $page) => $page
        ->component('sales/CustomersList')
        ->has('list.rows', 1));
});
```

[Testing](testing.md) shows how to test forms, permissions and pages in a modal.
