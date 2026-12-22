# Create an App

An app is an area of work such as Sales or HR. It has its own navigation, a dashboard and the lists and forms you add to
it. In this chapter you create an app and put its first list into it.

## Creating the App

```bash
php artisan noerd:make-app
```

The command asks for three things:

1. **Title**: the name people read, such as `Sales`.
2. **Name**: the key of the app, such as `SALES`. It consists of capital letters, digits and hyphens. In paths and commands
   it is written in lowercase.
3. **Icon**: the name of a [Lucide icon](https://lucide.dev/icons), such as `handshake`.

At the end it asks whether to assign the app to your tenants. Say yes, and the app appears at `/noerd/apps`.

The command wrote these files:

| File | What it is |
|---|---|
| `app/Dashboards/SalesDashboard.php` | The class of the [dashboard](dashboards.md) |
| `app-configs/sales/dashboards/sales-dashboard.yml` | The cards of the dashboard |
| `resources/js/noerd/pages/sales/SalesDashboard.tsx` | Its page; you only need it to change the look |
| `app-configs/sales/navigation.yml` | The [navigation](navigation.md) of the app |
| `routes/web.php` | A new line with the route of the dashboard |
| `database/migrations/…_add_sales_tenant_app.php` | Registers the app on your other systems |

Commit the migrations. They create the app on staging and production when you deploy.

## Adding a List and a Form

An app shows records, so it needs a model with a table first:

```bash
php artisan make:model Customer -m
```

```php
Schema::create('customers', function (Blueprint $table) {
    $table->id();
    $table->foreignId('tenant_id')->constrained('noerd_tenants');
    $table->string('name');
    $table->string('email')->nullable();
    $table->string('city')->nullable();
    $table->decimal('revenue', 10, 2)->nullable();
    $table->timestamps();
});
```

Every record belongs to a [tenant](tenants.md), so `tenant_id` is always there. The trait `NoerdModel` fills it, and makes
sure that nobody reads the records of another tenant:

```php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Noerd\Traits\NoerdModel;

class Customer extends Model
{
    use NoerdModel;

    protected $guarded = [];
}
```

Then let noerd describe the model:

```bash
php artisan migrate
php artisan noerd:make-resource Customer --app=sales
npm run build
```

Accept the navigation entry when the command asks. Open the app and click **Customers**: you can create, search, sort,
change and delete customers. With a few lines of YAML the list then looks like this:

![The list of customers in the app Sales](https://noerd.dev/assets/list.png)

What you have now is a [resource](resources.md). From here you mostly edit two files, `customers-list.yml` for the
[list](list-view.md) and `customer-detail.yml` for the [form](detail-view.md), and reload the page. Check your YAML at any time:

```bash
php artisan noerd:lint
```

## Assigning the App

An app is visible to the tenants it is assigned to. You can do that later, too:

```bash
php artisan noerd:assign-apps-to-tenant
```

With `--migration` the command writes a migration instead, so that the next deployment assigns the app on your other
systems. See [Apps of a tenant](tenants.md#apps-of-a-tenant).

## An App as a Module

If your project uses modules, the command first asks where the app should live. **Project** gives you the files above.
**Module** creates a Composer package in `app-modules/sales/`, registers it with Composer and installs it. Choose it for an
app you want to use in more than one project. Everything else works the same way. See
[Creating Modules](creating-modules.md).

## Without Questions

```bash
php artisan noerd:make-app --title="Sales" --name=SALES --icon=handshake
php artisan noerd:assign-apps-to-tenant --tenant=all --apps=SALES --no-interaction
```

All options stand in [Commands](commands.md#noerdmake-app). With `--route` the app opens a page you already have, instead of
a new dashboard.

## A Longer Tutorial

[Build a customer list](https://noerd.dev/guides/build-a-customer-list) and
[Build an HR app](https://noerd.dev/guides/build-an-hr-app) lead you step by step through a complete app.
