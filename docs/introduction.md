# Introduction

noerd is a Laravel package for business software: customers, orders, employees, invoices. You describe a type of record
once, with one PHP class and two short YAML files. noerd turns that into a list and a form with search, filters,
validation and permissions, a REST API, and tools for AI assistants.

It runs in a new Laravel project or beside an existing application. Your login, routes and frontend stay as they are.

## One Record, Every Channel

Say you have an Eloquent model `Customer` with a table. One command describes it to noerd:

```bash
php artisan noerd:make-resource Customer --app=sales
```

It reads the columns of the table and writes a **resource**, the class where your own rules go later:

```php
namespace App\Resources;

use App\Models\Customer;
use Noerd\Resources\ModelResource;

final class CustomerResource extends ModelResource
{
    public static function model(): string
    {
        return Customer::class;
    }
}
```

one YAML file for the list and one for the form:

```yaml
# app-configs/sales/lists/customers-list.yml
title: Customers
apps:
  - SALES
channels:
  - screen
  - mcp
searchableColumns:
  - name
  - city
columns:
  - field: name
    label: Name
  - field: city
    label: City
  - field: revenue
    label: Revenue
    type: currency
```

```yaml
# app-configs/sales/details/customer-detail.yml
title: Customer
apps:
  - SALES
channels:
  - screen
  - mcp
fields:
  - field: name
    label: Name
    required: true
    span: 6
  - field: city
    label: City
    span: 6
  - field: revenue
    label: Revenue
    type: currency
    span: 6
```

and one line in your routes:

```php
Route::noerd('sales/customers', CustomerResource::class);
```

That is all of it. Each line under `channels:` opens the records to one more kind of client:

| Channel | Who uses it | What they get |
|---|---|---|
| `screen` | People in the browser | The list and the form, see [Pages & Routes](pages.md) |
| `api` | Other programs | `GET /api/resources/customers` and the other requests of the [REST API](rest-api.md) |
| `mcp` | People with an assistant such as Claude | `list_customers`, `create_customer` and more tools, see [MCP](mcp.md) |
| `agent` | Your own AI agents | The same tools in the background, see [AI Agents](agents.md) |

All of them take the same path through the same rules. If the form says that a name is required, an API call without a name
is refused too. If a person may not delete customers, their assistant may not either.

## The Building Blocks

Everything in noerd is made of a few parts. Each one has a generator.

| Part | What it is | Generator |
|---|---|---|
| **App** | An area of work such as Sales, with its own navigation and dashboard | [`noerd:make-app`](make-app.md) |
| **Resource** | A type of record: its list, its form and its rules | [`noerd:make-resource`](resources.md) |
| **Action** | A step that runs at once, such as "Mark as paid" | [`noerd:make-action`](actions.md) |
| **Dialog** | A step that asks for input first, such as "Send invoice" | [`noerd:make-dialog`](actions.md) |
| **Lookup** | A value that is looked up or calculated, without a change | [`noerd:make-lookup`](actions.md#lookups) |
| **Dashboard** | The start page of an app, with figures and links | [`noerd:make-dashboard`](dashboards.md) |
| **Settings** | A form for the settings of an app | [`noerd:make-settings`](settings-page.md) |
| **Custom page** | A page you design in React when a list or a form is not enough | [`noerd:make-custom-page`](custom-pages.md) |
| **Module** | Apps and resources as a Composer package, for several projects | [`noerd:make-module`](creating-modules.md) |

PHP holds the rules, YAML says what a screen shows, and React draws it. You need React only when a page should look
different from the standard.

## Words You Will Meet

- **Tenant**: a company, branch or customer that works in your installation. Every record belongs to one. An installation
  starts with a single tenant that nobody sees, and can get more later. See [Tenants](tenants.md).
- **Membership**: a person in a tenant. The membership has a **profile**, such as administrator or user, that says what the
  person may do. See [Users & Memberships](users.md) and [Permissions](permissions.md).
- **Modal**: a page shown above another page. Every page of noerd can be opened that way. See [Modals](modal.md).
- **Setup**: the area for administrators, with users, apps, languages and system settings.
- **Project and module**: an app lives either in your Laravel project or in a package of its own. See
  [Directory Structure](structure.md).

## Where to Go Next

1. [Install noerd](installation.md) in a new or an existing project.
2. [Create your first app](make-app.md) with a list and a form.
3. Read [Resources](resources.md), then [Lists](list-view.md) and [Forms](detail-view.md). These three pages cover most of
   the daily work.
4. Look things up in [Field Types](field-types.md) and [Commands](commands.md).

If you work with a coding assistant, [Laravel Boost](coding-assistants.md) teaches it the rules of noerd.
