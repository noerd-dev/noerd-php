# noerd

[![Total Downloads](https://img.shields.io/packagist/dt/noerd/framework.svg)](https://packagist.org/packages/noerd/framework)
[![Latest Stable Version](https://img.shields.io/packagist/v/noerd/framework.svg)](https://packagist.org/packages/noerd/framework)

**Build business apps and admin panels with Laravel. Describe a record once and get its list, its
form, a REST API and tools for AI assistants.**

<img src="https://noerd.dev/assets/Noerd.gif?v=2" alt="noerd" width="100%">

## What is noerd?

noerd is a Laravel package for the software a company works with every day: customers, orders,
employees, invoices. You describe each type of record with one PHP class and two short YAML files,
one for its list and one for its form. noerd turns them into finished screens with search, filters,
sorting, validation and permissions.

The screens are **Inertia pages drawn with React**. noerd runs in a new Laravel project or next to an
existing application, whose login, routes and frontend it leaves alone.

## What you build with

Everything in noerd is made of a few building blocks, and each one has a generator:

| Building block | What it is | Create it with |
|---|---|---|
| **App** | An area of work such as Sales or HR, with its own navigation and dashboard | `noerd:make-app` |
| **Resource** | A type of record: its list, its form and its rules | `noerd:make-resource` |
| **Action** | A step that runs at once, such as "Mark as paid" | `noerd:make-action` |
| **Dialog** | A step that asks for input first, such as "Send invoice" | `noerd:make-dialog` |
| **Lookup** | A value that is calculated and shown, without changing anything | `noerd:make-lookup` |
| **Dashboard** | The start page of an app, with figures and links | `noerd:make-dashboard` |
| **Settings** | A settings page for your users | `noerd:make-settings` |
| **Custom page** | A page you design yourself when a list or a form is not enough | `noerd:make-custom-page` |
| **Module** | Apps and resources as a Composer package, to use in several projects | `noerd:make-module` |

## Why noerd?

- **One definition, every channel.** The same resource serves the screens, the REST API, MCP
  clients such as Claude and your own AI agents. Validation and permissions are the same everywhere,
  and each YAML file says which channels it is open to. (MCP needs the package `noerd/mcp-php`, agents
  `noerd/agents-php`.)
- **React, and the code is yours.** Every view is a real page with its own URL. The page
  files are in your project, so you can change one whenever the standard is not enough.
- **It leaves your application alone.** noerd has its own login guard, tables, routes and frontend
  entry. It never changes your `config/auth.php`.
- **Files, not clicks.** Lists, forms and navigation are YAML files in your repository. You review
  and deploy them like code, and `php artisan noerd:lint` finds mistakes in them.
- **Ready for several companies.** Every record belongs to a tenant from the first day. While you
  need only one, nobody sees it. A second one is a setting, not a rebuild.
- **Permissions are built in.** Every read and write passes the same check, on every channel. What
  is not allowed is refused.
- **Made for coding with AI.** noerd ships guidelines and skills for Laravel Boost, so a coding
  assistant knows how to build with it.

## Requirements

- PHP 8.5 or later with `intl` and `mbstring`
- Laravel 13 with MySQL, MariaDB or SQLite
- Node.js `^20.19` or `>=22.12` with npm

## Installation

```bash
composer require noerd/framework
php artisan noerd:install
```

The installer asks a few questions:

1. **Modules:** does the project use modules in `app-modules/`? See
   [With or without modules](#with-or-without-modules). If you are not sure, answer "No".
2. **Migrations:** create the tables of noerd now?
3. **Admin user:** name, e-mail address and password of the first user.
4. **Frontend build:** install the npm packages and build the frontend?

Then open `/noerd/apps` and sign in.

In a script, pass the answers as options:

```bash
php artisan noerd:install --no-interaction --migrate --build
php artisan noerd:admin --super-admin --name="Jane Doe" --email=jane@example.com --password=...
```

Add `--modules` if the project uses modules.

## With or without modules

An app can live in two places. Both give you the same screens, features and commands.

| | Without modules | With modules |
|---|---|---|
| **The code lives in** | your Laravel project: `app/`, `app-configs/`, `resources/js/noerd/` | a Composer package per app: `app-modules/sales/` |
| **Good for** | one project with its own apps | apps you use in several projects, or a large project with clear borders |
| **Namespace** | `App\` | `Noerd\Sales\` |
| **Brings along** | nothing extra | its own migrations, translations, tests and an install command |

**Start without modules if you are not sure.** You can change your mind at any time, and one project
can have both kinds of apps: set `generators.search_modules` in `config/noerd.php` to `true`, and the
commands ask where to write.

## Tutorial: your first app

You build a small sales app with a list of customers. It takes about five minutes. Where the two ways
differ, both are shown.

### 1. Create the app

```bash
php artisan noerd:make-app
```

Enter `Sales` as the title, `SALES` as the name and `handshake` as the icon.

- **Without modules:** say yes when the command offers to assign the app.
- **With modules:** the command first asks where the app should live. Choose the module. It creates
  `app-modules/sales/`, registers the package with Composer and installs the app.

The app now appears at `/noerd/apps`, with an empty dashboard.

### 2. Create the model

**Without modules:**

```bash
php artisan make:model Customer -m
```

**With modules:** create the migration in the module, and the model by hand as
`app-modules/sales/src/Models/Customer.php`:

```bash
php artisan make:migration create_sales_customers_table --path=app-modules/sales/database/migrations
```

Add the columns to the new migration. Every record belongs to a tenant, so `tenant_id` is always one
of them. In a module the table is called `sales_customers`, so that it never clashes with the table
of another module:

```php
Schema::create('customers', function (Blueprint $table) {
    $table->id();
    $table->foreignId('tenant_id')->constrained('noerd_tenants');
    $table->string('name');
    $table->string('email')->nullable();
    $table->string('status')->default('lead');
    $table->decimal('revenue', 10, 2)->nullable();
    $table->date('customer_since')->nullable();
    $table->timestamps();
});
```

The trait `NoerdModel` fills `tenant_id` and makes sure nobody reads the records of another tenant:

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

In a module the namespace is `Noerd\Sales\Models`, and the model names its table:

```php
protected $table = 'sales_customers';
```

Then create the table:

```bash
php artisan migrate
```

### 3. Create the resource

```bash
php artisan noerd:make-resource Customer --app=sales
npm run build
```

The command adds the route itself and asks for the navigation entry; accept it. Open the Sales app and
click **Customers**: you can create, search, sort, filter, edit and delete customers.

The command read the columns of your table and wrote these files:

| Content | Without modules | With modules, in `app-modules/sales/` |
|---|---|---|
| The resource class, the place for your own rules | `app/Resources/CustomerResource.php` | `src/Resources/CustomerResource.php` |
| The list | `app-configs/sales/lists/customers-list.yml` | the same path |
| The form | `app-configs/sales/details/customer-detail.yml` | the same path |
| The two pages | `resources/js/noerd/pages/sales/` | `resources/js/pages/` |
| The route | `routes/web.php` | `routes/sales-routes.php` |

The route is a single line. It covers the list, the form and everything they need:

```php
Route::noerd('sales/customers', CustomerResource::class);
```

**With modules** the YAML files exist twice: in the module, which ships them to other projects, and in
`app-configs/` of your project, which is the copy that counts here. Make each change of the next steps
in both.

### 4. Make it yours

The status is still plain text. In `customers-list.yml`, turn it into a colored badge and show the
revenue as an amount of money:

```yaml
columns:
  - field: name
    label: Name
  - field: status
    label: Status
    type: badge
    options:
      - value: lead
        label: Lead
        color: yellow
      - value: active
        label: Active
        color: green
  - field: revenue
    label: Revenue
    type: currency
```

Add a filter above the list:

```yaml
filters:
  - field: status
    label: Status
    options:
      - value: lead
        label: Lead
      - value: active
        label: Active
```

And in `customer-detail.yml`, let people choose the status instead of typing it:

```yaml
  - field: status
    label: Status
    type: select
    span: 6
    default: lead
    options:
      - value: lead
        label: Lead
      - value: active
        label: Active
```

Reload the page. YAML changes need no build. Check your files at any time with:

```bash
php artisan noerd:lint
```

### 5. Add a button

Create a step of your own:

```bash
php artisan noerd:make-action ActivateCustomer --resource=customer
```

With modules, add `--app=sales`.

Write what it does into the new file, `app/Actions/ActivateCustomer.php` or
`app-modules/sales/src/Actions/ActivateCustomer.php`:

```php
public function handle(Customer $customer): void
{
    $customer->update(['status' => 'active']);

    $this->answer(__('The customer is active.'));
}
```

And add the button to `customer-detail.yml`:

```yaml
actions:
  - label: Activate
    action: activate_customer
```

That is the whole pattern: a class for the logic, a line of YAML for the place where people find it.

### 6. Use the app in another project

This step is for **modules** only. A generated module is named `noerd/{name}` and meant for a path or a
private Composer repository. Once the other project knows that repository, two commands install it:

```bash
composer require noerd/sales
php artisan noerd:install-sales
```

More in [Creating modules](https://noerd.dev/docs/creating-modules).

## A look at what else there is

**Languages.** A new installation speaks English. German, Spanish and French are included: add them
under Setup → Languages. Any other language is a JSON file in your project.
[Languages](https://noerd.dev/docs/languages)

**Several tenants.** Switch them on when a second company, branch or customer joins. The records you
have stay as they are. [Tenants](https://noerd.dev/docs/tenants)

```dotenv
NOERD_TENANTS=true
```

**AI assistants.** With the package `noerd/mcp-php` people work with their records from Claude or any
other MCP client, signed in as themselves and with their own permissions. The generated lists and
forms are open to it from the start.
[MCP](https://noerd.dev/docs/mcp)

**AI agents.** With `noerd/agents-php` you write agents that work in the background. Each one acts as
an account of its own and gets only the tools you name. Every call is logged, with its costs.
[AI agents](https://noerd.dev/docs/agents)

**REST API.** Other programs read and write the same records. Add `api` to the `channels:` of a list
and a form, create a token for a person in a tenant, and read the customers:

```bash
php artisan noerd:api-token jane@example.com
curl -H "Authorization: Bearer noerd_..." https://example.test/api/resources/customers
```

[REST API](https://noerd.dev/docs/rest-api)

**Who may use what.** `apps:` and `access:` in a YAML file decide who can open a screen, the profile
of a person what they may do there. [Access](https://noerd.dev/docs/access),
[Permissions](https://noerd.dev/docs/permissions)

**Look and feel.** Colors, logo and the style of the forms are set in `config/noerd.php`. Form
themes are `default`, `compact` and `numbered`. [Brand](https://noerd.dev/docs/brand),
[Themes](https://noerd.dev/docs/themes)

```php
'appearance' => [
    'theme' => env('NOERD_THEME', 'default'),
],
```

**Sign-in.** People sign in with their e-mail address, or with a username if you switch it on. The
password login can be turned off in favor of single sign-on.
[Authentication](https://noerd.dev/docs/auth)

**More for lists and forms.** Bulk actions, cards instead of rows, tabs, related records,
file uploads, rich text and your own field types. [List view](https://noerd.dev/docs/list-view),
[Detail view](https://noerd.dev/docs/detail-view), [Field types](https://noerd.dev/docs/field-types)

## API stability

noerd is in its `0.x` series. The public API is what an application and a module build on:

- the resource classes (`Noerd\Resources\Resource`, `ModelResource`) with their hooks, the
  `ResourceGateway` and the static API of a resource
- actions, dialogs and lookups (`Action`, `Dialog`, `Lookup`), custom pages with their `#[Tool]`
  methods, settings (`Noerd\Settings`) and dashboards (`Noerd\Dashboard`)
- `Route::noerd()`, the hooks of `NoerdModuleServiceProvider` and the registries the
  [documentation](docs/README.md) names
- the traits `NoerdModel` and `BelongsToTenant`
- the test API in `src/Testing/` (`Noerd\Testing\`)
- the YAML schema of the app configs (`resources/schema/app-configs.json`)

Internal is everything marked `@internal`. It may change in any release.

While noerd is at `0.x`, a breaking change of the public API comes only with a new minor version
(`0.2` → `0.3`), never with a patch release, and is listed in the [changelog](CHANGELOG.md).

## Documentation

The full documentation is at **[noerd.dev/docs](https://noerd.dev/docs)**. Good places to continue:

- [Introduction](https://noerd.dev/docs/introduction) and [directory structure](https://noerd.dev/docs/structure)
- [Create apps](https://noerd.dev/docs/make-app) and [modules](https://noerd.dev/docs/creating-modules)
- [Resources](https://noerd.dev/docs/resources), [list view](https://noerd.dev/docs/list-view) and [detail view](https://noerd.dev/docs/detail-view)
- [Pages](https://noerd.dev/docs/pages), [custom pages](https://noerd.dev/docs/custom-pages) and [dashboards](https://noerd.dev/docs/dashboards)
- [Commands](https://noerd.dev/docs/commands) and [configuration](https://noerd.dev/docs/configuration)
- [Testing](https://noerd.dev/docs/testing)
- [MCP](https://noerd.dev/docs/mcp), [AI agents](https://noerd.dev/docs/agents) and [coding assistants](https://noerd.dev/docs/coding-assistants)

The same pages come with the package, in the folder [`docs/`](docs/README.md).

## Help and contributing

Found a bug? Please [open an issue](https://github.com/noerd-dev/noerd-php/issues) with the steps to
reproduce it and your versions of noerd and Laravel.

To work on noerd itself, add it to a project as a git submodule:

```bash
git submodule add https://github.com/noerd-dev/noerd-php.git app-modules/noerd
composer config repositories.noerd '{"type": "path", "url": "app-modules/noerd", "options": {"symlink": true}}'
composer require noerd/framework:@dev
php artisan noerd:install
```

Changes in `app-modules/noerd` take effect at once. The contributor workflow is described in
[`CONTRIBUTING.md`](CONTRIBUTING.md).

## License

noerd is open-source software under the [MIT license](https://opensource.org/licenses/MIT).
