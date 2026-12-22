# Tenants

A tenant is a company, a branch or a customer that works in your installation. It sees its own records and nobody else's.
Every installation has at least one, even if nobody notices it.

A model belongs to a tenant when it uses the trait `NoerdModel` and its table has the column `tenant_id`:

```php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Noerd\Traits\NoerdModel;

class Invoice extends Model
{
    use NoerdModel;

    protected $guarded = [];
}
```

```php
Schema::create('invoices', function (Blueprint $table): void {
    $table->id();
    $table->foreignId('tenant_id')->constrained('noerd_tenants')->cascadeOnDelete();
    $table->string('number');
    $table->string('status')->default('open');
    $table->date('due_date')->nullable();
    $table->decimal('total', 12, 2)->nullable();
    $table->json('custom_attributes')->nullable();
    $table->timestamps();
});
```

From now on Eloquent takes care of the tenant:

```php
Invoice::create(['number' => '2026-001']);   // tenant_id is filled in
Invoice::all();                              // only the invoices of the current tenant
```

The current tenant is the one the signed-in person works in. Code that runs without a person, such as a scheduled command,
[says which tenant it works for](#code-without-a-signed-in-person).

Who belongs to a tenant is described under [Users & Memberships](users.md).

## One Tenant Now, Several Later

At first there is a single tenant, and no page mentions it. If your application is for one company, you can forget about
tenants, apart from the trait and the column.

When you need a second one, switch tenants on and create it:

```ini
NOERD_TENANTS=true
```

```bash
php artisan noerd:make-tenant --name=Acme --admin=jane@example.com --apps=sales
```

The existing records stay where they are, because they carry their tenant from the first day. People who belong to several
tenants now get a switcher, and the setup shows a page **Tenants**.

If you switch it off again, no further tenant can be created. Existing ones stay visible.

In code, `Tenancy::multiple()` of `Noerd\Helpers\Tenancy` tells you whether the pages speak of tenants. Use it to hide what
makes sense only with several. In a [navigation](navigation.md) that is `showIfFeature: multipleTenants`, on a route the
[middleware](auth.md#protecting-your-own-routes) `noerd.feature:multipleTenants`.

## NoerdModel (Eloquent Models)

Use the trait on every model whose table has a `tenant_id`, also in an installation with one tenant. `noerd:lint` finds
models that lack it. The trait does four things:

- It limits every query to the current tenant and fills `tenant_id` in new records.
- It casts `custom_attributes` to an array, for the [fields of a single project](creating-modules.md#custom-attributes-of-a-project).
- It brings Laravel's `HasFactory`. In a package it finds the factory next to the model: `Acme\Sales\Models\Invoice` uses
  `Acme\Sales\Database\Factories\InvoiceFactory`.
- It lets a model say why a record [must not be deleted](#preventing-a-deletion).

A record is written only in its own tenant. If you create one with the `tenant_id` of another tenant, or change the
`tenant_id` of an existing one, noerd throws a `TenantMismatchException`. This protects you from mixing up the data of two
customers. `saveQuietly()` and `insert()` fire no Eloquent events, so they skip this check and fill in no `tenant_id`.

### Preventing a Deletion

Return a reason from `deletionBlocker()`, and the record stays:

```php
public function deletionBlocker(): ?string
{
    return $this->status === 'paid' ? __('A paid invoice cannot be deleted.') : null;
}
```

The form then has no delete button, the REST API and MCP answer with the reason, and `$invoice->delete()` in your own code
throws a `DeletionBlockedException`. To throw an exception of your own, override `deletionBlockedException()`.

Like every Eloquent event, this does not cover `Invoice::query()->delete()` and a cascade in the database. It is also
skipped when the whole tenant is deleted.

### Reading Another Tenant

Two scopes change the tenant of a single query:

```php
Invoice::query()->ofTenant($tenantId)->count();   // this tenant
Invoice::query()->acrossTenants()->count();       // all tenants
```

They lift only the limit to the tenant. Soft deletes and other scopes stay, and relations you load with the result are
still limited to the current tenant.

> **Warning:** Do not use `withoutGlobalScopes()` for this. It also removes soft deletes and the
> [read permission](permissions.md#guarding-your-own-queries). `noerd:lint` reports it as an error.

## Code Without a Signed-In Person

A scheduled command, a webhook or a public page has nobody signed in, so there is no current tenant. A query on a tenant
model then throws a `MissingTenantContextException`, because without a tenant it would read the records of all customers.
Say for whom the code works:

```php
use Noerd\Services\TenantContextService;

TenantContextService::run($invoice->tenant_id, function () use ($invoice): void {
    Reminder::create(['invoice_id' => $invoice->id]);
});
```

Inside the closure queries and new records belong to this tenant. Afterwards the former tenant counts again. `run()` returns
what the closure returns.

There is still nobody signed in, so use your models and services here. The [resource classes](using-resources.md) refuse
such a call, because they check the permission of a person.

| Your code | What to do |
|---|---|
| Works on one record | `TenantContextService::run($record->tenant_id, ...)` |
| Goes through all tenants | A loop over `NoerdTenant`, each in `run()` |
| Is a public page or an API of your own | `TenantContextService::set($tenantId)` in its middleware |
| Is a queued job | Nothing. It runs in the tenant of the code that dispatched it. |
| Reads or writes data that belongs to no tenant | `TenantContextService::system(...)` |

A scheduled command for all tenants looks like this:

```php
use App\Models\Invoice;
use Noerd\Models\NoerdTenant;
use Noerd\Services\TenantContextService;

foreach (NoerdTenant::all() as $tenant) {
    TenantContextService::run($tenant->id, function (): void {
        Invoice::query()
            ->where('status', 'open')
            ->whereDate('due_date', '<', today())
            ->each(function (Invoice $invoice): void {
                SendReminder::dispatch($invoice);
            });
    });
}
```

If only a few records of a big installation are affected, find them with one query and open the tenant for each:

```php
Invoice::query()->acrossTenants()->where('status', 'open')->each(function (Invoice $invoice): void {
    TenantContextService::run($invoice->tenant_id, function () use ($invoice): void {
        SendReminder::dispatch($invoice);
    });
});
```

> **Warning:** Dispatch a job in a closure with a body, as above, and not in a short `fn () => SendReminder::dispatch(...)`
> passed to `run()`. The short form returns the pending job, and Laravel sends it only after `run()` has ended. The job then
> has no tenant.

> **Warning:** Inside `system()` a query sees the records of every tenant, and a new record gets no `tenant_id`. A job
> dispatched there works the same way. Use it for data of the installation, not to get rid of an exception. It is also the
> only place where a record can move to another tenant.

## Where the Tenant Comes From

The tenant is decided once, where a call enters your application:

| The call comes from | The tenant is |
|---|---|
| The browser or [MCP](mcp.md) | The one the person has selected |
| The [REST API](rest-api.md) | The one of the token |
| An [AI agent](agents.md) | The one it was started for |
| A queued job | The one of the code that dispatched it |
| A command, a webhook, a public page | The one you name |

Everything behind it can ask for the tenant, so you do not need to pass a `$tenantId` through your services:

```php
use Noerd\Helpers\TenantHelper;

$tenantId = TenantHelper::requireTenantId();
```

`requireTenantId()` throws an exception if there is no tenant. `currentTenantId()` returns `null` instead.

Only an account of noerd counts here. If your application has a [login of its own](auth.md#beside-an-existing-login), its
users never select a tenant.

The selected tenant belongs to the person, not to the browser. When they switch, all their open pages and their assistant
follow. A page that was still open for the former tenant cannot save into the new one: noerd refuses the save and loads the
page again. In code, `$user->selected_tenant_id` reads and writes the selection.

Somebody who belongs to no tenant sees a page that says so, and every query finds nothing.

## Apps of a Tenant

A tenant sees only the [apps](make-app.md) it was given. Usually you assign them on the console:

```bash
php artisan noerd:assign-apps-to-tenant --tenant=Acme --apps=sales
php artisan noerd:assign-apps-to-tenant --tenant=Acme --remove=sales
```

With `--migration` the command writes a migration instead. Commit it, and every server makes the same change when you
deploy. See [Commands](commands.md#tenants-and-their-apps-at-once-or-as-a-migration).

Administrators sort and hide the apps of their tenant under **Setup → Apps**, but they cannot add one.

In code you use the tenant:

```php
$tenant->assignApp('SALES');
$tenant->assignApp('PARTY', ['is_hidden' => true]);   // works, but does not appear in the app bar
$tenant->removeApp('SALES');
```

Both take the name of the app, its id or a `NoerdApp`, and return `false` if there was nothing to change. A name nobody
registered throws an `InvalidArgumentException`. Taking an app away deletes no data. A new app stands at the end of the app
bar, unless you pass a `sort_order`.

To change several apps or tenants at once, use the service behind the command:

```php
use Noerd\Services\TenantAppAssignmentsService;

$result = app(TenantAppAssignmentsService::class)->assign(['SALES', 'CRM'], ['Acme', 'Globex']);

$result->changes();   // what was assigned
$result->notices();   // what was skipped, such as an unknown app or tenant
```

`remove($apps, $tenants)` takes the apps away. Tenants are named by id or name, and without them the call counts for all.
`hidden: true` assigns the apps hidden. `installable($tenant)` lists the apps a tenant does not have yet.

### Reacting to a New App

An app often needs some first records, such as default categories. Create them when a tenant gets the app:

```php
use App\Models\InvoiceCategory;
use Illuminate\Support\Facades\Event;
use Noerd\Events\TenantAppAssigned;

Event::listen(function (TenantAppAssigned $event): void {
    if ($event->appName === 'SALES') {
        InvoiceCategory::firstOrCreate(['name' => 'Services']);
    }
});
```

The listener runs in the tenant, so the records belong to it. The event is fired only by the methods above, which is why
you should not write the relation `tenantApps()` with `attach()` or `sync()`.

These are all events around a tenant. Each one runs in the tenant it is about:

| Event in `Noerd\Events` | Fired when |
|---|---|
| `TenantCreated` | A tenant was created and has its languages and countries |
| `TenantAppAssigned` | A tenant got an app |
| `TenantMemberRemoved` | A [membership ended](users.md#when-a-membership-ends) |
| `TenantDeleting` | A tenant is about to be deleted |

Listen to `TenantCreated` rather than to Eloquent's `created` event of `NoerdTenant`, which comes before the tenant is
ready.

## One Record per Tenant

Settings exist once per tenant. The trait `TenantSingleton` gives a model `forTenant()` and `updateForTenant()` for this
one record. See [Settings Pages](settings-page.md#tenant-singleton-models).

## Creating a Tenant

`noerd:make-tenant` creates a tenant with an administrator and its apps. To offer it in your own application, for example
after a registration, call the service:

```php
use Noerd\Services\TenantProvisioningService;

$tenant = app(TenantProvisioningService::class)->create('Acme', admin: $user, apps: ['SALES']);
```

`copyAppsFrom: $otherTenant` gives it the apps of another tenant. The name has 3 to 50 characters. While
`NOERD_TENANTS` is off, a second tenant is refused with a `ValidationException`.

The service does not ask whether the person may do this. `Tenancy::mayCreateTenant($user)` answers it: tenants are switched
on, and the person administers the current one.

## Deleting a Tenant

> **Warning:** Deleting a tenant deletes its records. There is no way back except a backup.

```bash
php artisan noerd:delete-tenant --tenant=Acme
```

The command shows how many members the tenant has and asks before it deletes. In code it is
`app(TenantProvisioningService::class)->delete('Acme')`, with the name or the id. The service asks nobody, so check
`AccessHelper::isSuperAdmin()` first.

All memberships end, but the accounts stay. A super admin can delete those that belong to no tenant any more.

The records go with the foreign key of `tenant_id`, if it is declared with `cascadeOnDelete()` as in the first example. If a
table has no such key, or if there are files to remove, do it in a listener:

```php
use App\Models\ImportLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Noerd\Events\TenantDeleting;

Event::listen(function (TenantDeleting $event): void {
    ImportLog::query()->delete();

    $folder = (string) $event->tenant->id;

    DB::afterCommit(fn () => Storage::disk('invoices')->deleteDirectory($folder));
});
```

Everything happens in one transaction. If a listener throws an exception, the tenant and its records stay. That is why the
example deletes the files only after the commit.
