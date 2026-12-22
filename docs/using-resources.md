# Using Resources in Code

Sometimes your own code works with records for a person: an [action](actions.md) that creates a customer, a tool of a
[custom page](custom-pages.md), a page you wrote yourself. Call the [resource](resources.md) then, much like you would
call an Eloquent model:

```php
use App\Resources\CustomerResource;

$customer = CustomerResource::findOrFail($id);

$customer->update(['status' => 'active']);
```

This is more than `Customer::find()`. The call checks the tenant, the permissions of the person and the rules of the
form, exactly as if the person had used the screen.

Code that runs without a person, such as a queued job or an import, works differently. See [Code Without a
Person](#code-without-a-person).

## The Static API

### Reading a Record

```php
$customer = CustomerResource::find($id);        // null when there is no such record in the tenant
$customer = CustomerResource::findOrFail($id);  // throws a ModelNotFoundException instead

$customer->name;
$customer['email'];
$customer->get('defaultAddress.city', '-');
$customer->id();
$customer->toArray();
```

You get a `Record`, not a model. It holds the values a client reads: the fields of the form, or the columns of the list
for a resource without a form. A field no screen shows is missing. `$customer->model()` returns the Eloquent model
behind it, for example to hand it to a service.

### Querying Records

```php
$customers = CustomerResource::where('status', 'active')
    ->where('revenue', '>=', 10000)
    ->whereIn('city', ['Berlin', 'Hamburg'])
    ->search('ada')
    ->orderBy('name')
    ->limit(10)
    ->get();
```

| Method | What it does |
|---|---|
| `query()` | Starts a query without a condition |
| `where($field, $value)`, `where($field, $operator, $value)` | Narrows by a filter of the list or a readable column. The operators are `=`, `!=`, `<>`, `<`, `<=`, `>`, `>=`, `like` and `not like` |
| `whereIn($field, $values)` | One of several values |
| `search($term)` | Searches like the search field of the list |
| `view($name)` | Reads like a [view of the list](list-view.md) |
| `orderBy($field, $direction)`, `latest($field)` | Sorts. `latest()` takes `created_at` when you name no field |
| `limit($number)`, `take($number)` | Reads at most so many |
| `get()`, `first()`, `count()`, `exists()` | Runs the query |
| `builder()` | The Eloquent query, for what the methods above cannot say. Only read with it |

A key of `custom_attributes` works as a field too. A field the person cannot read throws an `InvalidArgumentException`.

### Writing Records

```php
$customer = CustomerResource::create(['name' => 'Ada GmbH', 'email' => 'mail@example.com']);

$customer->update(['city' => 'Berlin']);
$customer->delete();

CustomerResource::destroy($id, $otherId);
```

You can write what the form of the resource offers. `update()` changes only the fields you name. When somebody else
changed the record after you read it, the update is refused. Call `$customer->refresh()` and try again.

### Running Actions and Lookups

`act()` runs an [action or a dialog](actions.md) by its name, `lookup()` a lookup:

```php
$invoice = InvoiceResource::findOrFail($id);

$invoice->act('send_invoice', ['email' => 'mail@example.com']);

$revenue = CustomerResource::findOrFail($invoice->customer_id)->lookup('customer_revenue', ['year' => 2026]);

InvoiceResource::act('import_invoices', data: ['file' => $file]);
```

`act()` returns what the step answered, for example `->message` and `->record`.

### When a Call Is Refused

| Exception | Why | Status |
|---|---|---|
| `Illuminate\Validation\ValidationException` | The input breaks a rule. The keys are the names of the fields | 422 |
| `Illuminate\Auth\Access\AuthorizationException` | The person may not do this | 403 |
| `Illuminate\Database\Eloquent\ModelNotFoundException` | The tenant has no such record | 404 |
| `Noerd\Resources\ResourceRefusedException` | The resource refuses with a reason, or somebody else changed the record | 422 or 409 |

Inside an action, a dialog or a tool you let them pass. noerd shows the message to the person and gives a client the
status.

## Code Without a Person

A queued job, a command or a public website has nobody whose permissions could be checked, so the static API throws a
`MissingResourceContextException`. Put the work into a service and call it from there and from the resource, as shown in
[Writing Through a Service](resources.md#writing-through-a-service):

```php
use App\Services\InvoiceService;
use Noerd\Services\TenantContextService;

TenantContextService::run($tenantId, fn () => $invoiceService->create($data));
```

The service uses your models and checks no permission. Do not use the static API inside a service or inside a resource
class. `noerd:lint` reports it there.

`TenantContextService::run()` names the tenant when none is known. A job runs in the tenant of the code that dispatched
it. See [Tenants](tenants.md).

To read records of another module from such code, use `Noerd\Resources\TenantRecords`. It takes the class of a model and
stays in the current tenant:

```php
use Noerd\Resources\TenantRecords;
use Vendor\Inventory\Models\Item;

$item = app(TenantRecords::class)->find(Item::class, $itemId);
$items = app(TenantRecords::class)->query(Item::class)->where('is_active', true)->get();
```

## Calling the Gateway

Behind the static API stands the `ResourceGateway`. Call it yourself when you have to say who asks and over which
channel, for example in a test that proves a rule for the REST API:

```php
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceGateway;

$gateway = app(ResourceGateway::class);
$context = ResourceContext::api()->as($user);

$customer = $gateway->create('customer', $context, ['name' => 'Ada GmbH']);

$page = $gateway->list('customer', $context, [
    'search' => 'ada',
    'filters' => ['status' => 'active'],
    'column_filters' => ['customer_since' => '>= 2026-01-01'],
    'sort' => 'name',
    'direction' => 'asc',
    'page' => 1,
    'per_page' => 50,
]);
```

A resource is named by its key here. `list()` also takes a `view` of the list. It refuses a `sort` the list does not
allow. A name it does not know, such as a filter, is refused on every channel but the screen, which ignores it.

| Method | Returns |
|---|---|
| `list($key, $context, $input)` | A page of models |
| `listValues($key, $context, $input)` | The same page as `data` and `meta`, as a client reads it |
| `rows($key, $context, $input)` | The same page as a paginator of arrays |
| `query($key, $context, $search, $filters, $view)` | The Eloquent query of the list |
| `export($key, $context, $input, $columns)` | All matching rows, read one after the other |
| `get($key, $context, $id)`, `read($key, $context, $id)` | A model, or the values a client reads |
| `values($key, $context, $model)` | The values of a model you have already |
| `create()`, `update()` | The written model |
| `delete($key, $context, $id)` | What the resource answered, or `null` |
| `act($key, $action, $context, $id, $data)` | The answer of an action or a dialog |
| `lookup($key, $lookup, $context, $id, $parameters)` | The value of a lookup |
| `options($key, $context, $field, $search)` | What a field may be set to |
| `preview($key, $context, $values, $changedField, $id)` | What a [reaction](resources.md#reactions) fills in |
| `schema($key, $context)`, `writableFields($key, $context, creating: true)` | The fields, rules and steps of the resource |

A [dialog without a resource](actions.md#a-dialog-without-a-resource) runs through `Noerd\Resources\DialogGateway`:
`act($name, $context, $data)`.

### Limits

How many records a page may hold and how many requests a person may send per minute in a tenant is set per channel,
under `resources.channels` in `config/noerd.php`:

| Channel | Records per page | Requests per minute |
|---|---|---|
| `screen` | 200 | No limit |
| `api` | 100 | 120, and 3000 per IP address |
| `mcp` | 50 | 60 |
| `agent` | 50 | 120 |

## The Context

A `ResourceContext` says who asks, in which tenant and over which channel:

```php
use Noerd\Resources\ResourceContext;

ResourceContext::screen();
ResourceContext::api();
ResourceContext::mcp();
ResourceContext::agent($tenantId, $user);

ResourceContext::api()->as($user);
```

The first three take the signed-in person and the current tenant. `as()` names another person. Every permission is
checked for the person of the context. A context without a person may do nothing.

The channel decides which screens count: with `ResourceContext::api()` a resource can only do what the YAML files with
`channels: api` offer. `screen()` also takes a form as an array and checks against it instead of the YAML, which is
handy in a [test](testing.md).

You rarely name a context for the static API. Inside an action, a dialog, a lookup or a tool it uses the context of that
call, and elsewhere the signed-in person. The channels of a second resource do not matter there: an assistant that runs
your action may create an invoice through it, even if the form of the invoice is closed for MCP. The permissions of the
person always count.

To act in another context, wrap the calls:

```php
use Noerd\Services\ResourceContextService;

app(ResourceContextService::class)->run(
    ResourceContext::screen()->as($user),
    fn () => CustomerResource::create(['name' => 'Ada GmbH']),
);
```
