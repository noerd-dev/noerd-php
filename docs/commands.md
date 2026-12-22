# Commands

This page lists every Artisan command of noerd with its options. Look a command up in the tables and follow the link to its
section. What you use a command for is explained on the pages the sections link to.

Most commands ask for what you do not name. In a script, name everything as an option and add `--no-interaction`. An option
marked as repeatable is written several times: `--apps=SALES --apps=INVENTORY`.

**Installing and updating**

| Command | What it does |
|---|---|
| [`noerd:install`](#noerdinstall) | Installs noerd into the project |
| [`noerd:update`](#noerdupdate) | Updates the published files of noerd |
| [`noerd:update-all`](#noerdupdate-all) | Updates noerd and every module |
| [`noerd:install-{module}`, `noerd:update-{module}`](#commands-of-modules) | Installs or updates one module |

**Checking and maintaining**

| Command | What it does |
|---|---|
| [`noerd:lint`](#noerdlint) | Finds mistakes in your YAML and your classes |
| [`noerd:channels`](#noerdchannels) | Shows what screens, REST API, MCP and agents offer |
| [`noerd:schema`](#noerdschema) | Writes a JSON Schema, so that your editor completes the YAML |
| [`noerd:cache`, `noerd:clear`](#noerdcache-and-noerdclear) | Writes or removes the cache |
| [`noerd:prune`](#noerdprune) | Deletes old sign-ins and temporary files |
| [`noerd:info`](#noerdinfo) | Prints the installed version |

**People, tenants and apps**

| Command | What it does |
|---|---|
| [`noerd:admin`](#noerdadmin) | Creates an administrator or promotes a user |
| [`noerd:make-tenant`](#noerdmake-tenant) | Creates a tenant |
| [`noerd:delete-tenant`](#noerddelete-tenant) | Deletes a tenant |
| [`noerd:make-app`](#noerdmake-app) | Creates an app |
| [`noerd:assign-apps-to-tenant`](#noerdassign-apps-to-tenant) | Gives apps to a tenant or takes them away |
| [`noerd:api-token`](#noerdapi-token) | Creates or revokes a token for the REST API |

**Generating code**

| Command | What it does |
|---|---|
| [`noerd:make-resource`](#noerdmake-resource) | A list and a form for a model |
| [`noerd:make-action`](#noerdmake-action) | A step that runs at once |
| [`noerd:make-dialog`](#noerdmake-dialog) | A step that asks for input |
| [`noerd:make-lookup`](#noerdmake-lookup) | A value that is only read |
| [`noerd:make-settings`](#noerdmake-settings) | A settings page |
| [`noerd:make-dashboard`](#noerdmake-dashboard) | The dashboard of an app |
| [`noerd:make-custom-page`](#noerdmake-custom-page) | A page you draw yourself |
| [`noerd:make-collection`](#noerdmake-collection) | A setup collection |
| [`noerd:make-theme`](#noerdmake-theme) | A form theme |
| [`noerd:make-module`](#noerdmake-module) | A module |

## Installing and Updating

### noerd:install

Publishes the files of noerd, runs the migrations, creates the first tenant and the first administrator, and sets up the
frontend. See [Installation](installation.md).

```bash
php artisan noerd:install
php artisan noerd:install --migrate --build --no-interaction
```

| Option | What it does |
|---|---|
| `--migrate` | Runs the migrations without asking, also on a production system |
| `--build` | Installs the npm packages and builds the frontend without asking |
| `--modules` | The project uses modules. Only counts on a fresh installation |
| `--force` | Overwrites the published YAML of the setup without asking |

Without a person to ask, the command creates no administrator. Run [`noerd:admin`](#noerdadmin) for that. If a migration fails,
it stops with exit code 1. To publish only the fonts again, run `php artisan vendor:publish --tag=noerd-assets`.

### noerd:update

Publishes new versions of the YAML of the setup and of the public assets. Run it after an update of the package, or
`noerd:update-all` if you use modules.

```bash
php artisan noerd:update
php artisan noerd:update --dry-run
```

| Option | What it does |
|---|---|
| `--dry-run` | Only lists the files that are new or differ, of noerd and of every module |
| `--force` | Overwrites the published YAML without asking |
| `--reset-navigation` | Replaces the navigation of the setup and of the profile with the original |
| `--build` | Builds the frontend afterwards |

Two things are never overwritten, not even with `--force`: your `config/noerd.php`, whose missing and obsolete keys the command
names, and the two navigations. After `--reset-navigation`, run the update commands of your modules. They add their entries again.

### noerd:update-all

Runs `noerd:update`, then the update command of every installed module, then `noerd:schema`.

```bash
php artisan noerd:update-all
php artisan noerd:update-all --force --except=inventory
```

| Option | What it does |
|---|---|
| `--force` | Overwrites the published YAML without asking |
| `--reset-navigation` | Replaces the navigation of every app with the original |
| `--dry-run` | Only runs `noerd:update --dry-run`, which covers the modules as well |
| `--build` | Builds the frontend after the update of noerd |
| `--except=` | Skips a module (`inventory`), a command (`noerd:update`) or the `schema`. Repeatable. A name nothing answers to stops the run |

Without `--force` the command asks for each file that exists, and keeps yours unless you say so. With `--no-interaction` it only
copies files that are missing. If one update fails, the others still run. A table at the end shows the result of each, and
the exit code is 1.

### Commands of Modules

Every module brings an install and an update command, for example `noerd:install-inventory` and `noerd:update-inventory`. They are
described in [Install & Update Commands](module-commands.md), with all [options](module-commands.md#options).

Two packages of noerd bring further commands:

| Command | What it does | Options |
|---|---|---|
| `noerd:install-mcp`, `noerd:update-mcp` | Installs or updates [MCP](mcp.md) | `--force`, `--migrate`, `--build` (install only) |
| `noerd-mcp:prune-requests` | Deletes old entries of the MCP access log | `--days=`, by default 90 |
| `noerd:install-agents`, `noerd:update-agents` | Installs or updates the package for [agents](agents.md) | `--force`, `--migrate` |
| `noerd-agents:prune-tool-calls` | Deletes logged tool calls of agents. Schedule it yourself | `--days=`, by default `tool_calls.retention_days` (90) |
| `noerd-agents:recalculate-ai-costs` | Computes the costs of runs that were stored without a price | `--since=`, by default the first of this month. `--all` for every run |
| `noerd-agents:set-limit {tenant} {usd?}` | Sets the monthly AI budget of a tenant in US dollars | `--unlimited`, `--default` for the limit of the installation |

## Checking and Maintaining

### noerd:lint

Checks the YAML files of the project and of its local modules, and the classes behind them. Run it after every change of a YAML
file, and in your CI.

```bash
php artisan noerd:lint
php artisan noerd:lint --path=vendor/acme/sales/app-configs --strict
```

| Option | What it does |
|---|---|
| `--project-only` | Leaves out the modules |
| `--path=` | Checks a further folder, for example of a module in `vendor`. Repeatable |
| `--strict` | Also fails on warnings |

The command ends with exit code 1 when it finds an error. These are errors:

- a file that cannot be parsed, and a key or value noerd does not know. For a typo it names the key you probably meant
- a field, column, condition or tab that does not exist
- a route, picklist, resource, lookup, icon or app that is not registered
- a screen without `channels:`, or without both `apps:` and `access:`
- an action or dialog the resource does not have, and a dashboard, custom page or dialog without its YAML
- a model whose records belong to a tenant, but that does not use `NoerdModel`
- a query that switches the tenant scope off with `withoutGlobalScopes()`

A warning is something that works but is probably not meant, such as a field that is read-only and required, a YAML file in a
folder nobody reads, or a copy in the project whose `apps:`, `access:` or `channels:` differ from its module. Add `-v` to list
every copy that differs from its module.

You can add a check of your own. Write a class that implements `Noerd\Contracts\Linter`, and register it in the `boot()` method
of a service provider:

```php
use Noerd\Contracts\Linter;

final class TitleLinter implements Linter
{
    public function lint(): array
    {
        return [[
            'file' => 'app-configs/sales/lists/customers-list.yml',
            'location' => 'title',
            'severity' => 'warning',
            'message' => 'The title is missing.',
        ]];
    }
}
```

```php
use Noerd\Services\LinterRegistryService;

$this->app->make(LinterRegistryService::class)->register(TitleLinter::class);
```

### noerd:channels

Shows for each resource, custom page and dialog what it offers on which channel. See
[What a channel offers](access.md#what-a-channel-offers-noerdchannels).

```bash
php artisan noerd:channels
php artisan noerd:channels --channel=mcp --resource=customer -v
php artisan noerd:channels --app=SALES --user=jane@example.com
```

| Option | What it does |
|---|---|
| `--channel=` | Only this channel: `screen`, `api`, `mcp` or `agent`. Repeatable |
| `--resource=` | Only this resource, by its key |
| `--app=` | Only what an app offers |
| `--module=` | Only what a module offers |
| `--user=` | Only what this person may do, by id, e-mail address or username |
| `--tenant=` | The tenant to check in, by id or name |
| `--outside` | Lists the routes that write without a resource, with their reason |
| `--json` | Prints JSON |
| `-v` | Names every request and every tool |

### noerd:schema

Writes a JSON Schema for each kind of YAML file, with the field types and picklists of your installation. An editor that
supports JSON Schema completes the keys and marks unknown ones. Run the command again after you installed a module.

```bash
php artisan noerd:schema
```

| Option | What it does |
|---|---|
| `--path=` | The folder to write to, by default `.schema` in your `app-configs` folder |

### noerd:cache and noerd:clear

`noerd:cache` stores the parsed YAML and the list of your resources, `noerd:clear` removes both. You rarely need them:
`php artisan optimize` and `php artisan optimize:clear` run them for you. While the cache exists, a changed YAML file has no
effect. See [Deployment](deployment.md).

```bash
php artisan noerd:cache
php artisan noerd:clear
```

### noerd:prune

Deletes old sign-ins, uploads nobody saved and downloads nobody fetched. Nothing runs it by itself, so add it to your
[scheduler](deployment.md#the-scheduler).

```bash
php artisan noerd:prune
```

| Option | What it does |
|---|---|
| `--login-days=` | How many days the sign-ins are kept, by default 365. Keep them longer than `oauth.max_days_since_sign_in` of [MCP](mcp.md#when-a-connection-ends) |

### noerd:info

Prints the installed version of noerd.

```bash
php artisan noerd:info
```

## People, Tenants and Apps

### noerd:admin

Creates an administrator. If you name a user, by id, e-mail address or username, the command makes that person an administrator
of all their tenants. It is also the only way to grant or withdraw the
[super admin](users.md#super-admin-installation-admin) right.

```bash
php artisan noerd:admin
php artisan noerd:admin --name="Jane Doe" --email=jane@example.com --password=secret-password
php artisan noerd:admin jane@example.com --super-admin
php artisan noerd:admin jane@example.com --revoke-super-admin
```

| Argument / option | What it does |
|---|---|
| `user` | The person to promote. Leave it out to create a new one |
| `--name=`, `--email=`, `--password=` | The new person. The password needs at least 8 characters |
| `--super-admin` | Also grants the super admin right |
| `--revoke-super-admin` | Withdraws the super admin right and changes nothing else. Not together with `--super-admin` |
| `--force` | Withdraws it even from the last super admin |

> **Note:** A person who belongs to no tenant yet becomes an administrator of every tenant.

### Tenants and Their Apps: At Once or as a Migration

You create and delete tenants, and give them apps, on the console. The next commands act at once. With `--migration` they write a
migration instead, which does the same on every system you deploy to:

```bash
php artisan noerd:assign-apps-to-tenant --tenant=all --apps=SALES --migration
php artisan migrate
git add database/migrations
```

The migration names tenants and apps by their name, because ids differ between systems. If a system does not have one of them, it is
skipped with a notice. It may run twice without harm.

### noerd:make-tenant

Creates a [tenant](tenants.md).

```bash
php artisan noerd:make-tenant
php artisan noerd:make-tenant --name=Acme --admin=jane@example.com --apps=SALES --apps=INVENTORY
```

| Option | What it does |
|---|---|
| `--name=` | The name, with 3 to 50 characters |
| `--admin=` | The sign-in name of an existing user who administers the tenant |
| `--apps=` | An app the tenant gets. Repeatable |
| `--migration` | Writes a migration. It leaves a tenant of that name alone, and rolling it back deletes nothing |

A second tenant needs `NOERD_TENANTS=true`, see [One tenant now, several later](tenants.md#one-tenant-now-several-later).

### noerd:delete-tenant

Deletes a tenant with all its records. The users stay. See [Deleting a tenant](tenants.md#deleting-a-tenant).

```bash
php artisan noerd:delete-tenant
php artisan noerd:delete-tenant --tenant=Acme --force --no-interaction
```

| Option | What it does |
|---|---|
| `--tenant=` | The tenant, by id or name |
| `--force` | Deletes without asking. Required with `--no-interaction` |
| `--migration` | Writes a migration. Rolling it back does not bring the tenant back |

> **Warning:** The records cannot be restored. Make a backup first.

### noerd:make-app

Creates an app with a dashboard, in the project or as a module. See [Create an App](make-app.md).

```bash
php artisan noerd:make-app
php artisan noerd:make-app --title="Sales" --name=SALES --icon=handshake
```

| Option | What it does |
|---|---|
| `--title=` | The name people read |
| `--name=` | The key of the app. `My App` becomes `MY-APP` |
| `--icon=` | A [Lucide icon](https://lucide.dev/icons), such as `handshake` |
| `--module` | Creates the app as a [module](creating-modules.md) |
| `--route=` | Opens an existing route instead of a new dashboard. Only in the project |
| `--vendor=` | The vendor of the module, by default the one of your project. Only with `--module` |

### noerd:assign-apps-to-tenant

Without options, the command shows all apps of a tenant, and you tick the ones it should have. With `--apps` and `--remove` it
changes only the apps you name. See [Apps of a tenant](tenants.md#apps-of-a-tenant).

```bash
php artisan noerd:assign-apps-to-tenant
php artisan noerd:assign-apps-to-tenant --tenant=Acme --apps=SALES --remove=HR
php artisan noerd:assign-apps-to-tenant --tenant=all --apps=SALES --apps=INVENTORY --hidden=INVENTORY
```

| Option | What it does |
|---|---|
| `--tenant=` | The tenant, by id or name, or `all`. Repeatable. Not needed while there is only one |
| `--apps=` | An app to assign. Repeatable |
| `--remove=` | An app to take away. Repeatable |
| `--hidden=` | One of the `--apps` that should not be shown in the app bar. Repeatable |
| `--migration` | Writes a migration. Rolling it back reverses the change |

If a tenant or an app is unknown, the command changes nothing.

### noerd:api-token

Creates the token a program uses for the [REST API](rest-api.md#tokens). It acts as one person in one tenant and is shown only
once. A new token replaces the former one.

```bash
php artisan noerd:api-token jane@example.com
php artisan noerd:api-token jane@example.com --tenant=Acme
php artisan noerd:api-token jane@example.com --tenant=Acme --revoke
```

| Argument / option | What it does |
|---|---|
| `user` | The person, by id, e-mail address or username |
| `--tenant=` | The tenant, by id or name. Not needed while there is only one |
| `--revoke` | Revokes the token |

## Scaffolding

The generators write code you then change. They keep a file that exists already, unless you confirm to overwrite it.

They write into your project, or into a module if `generators.search_modules` in `config/noerd.php` is `true`. `--app=` names the
target. Without it the command asks when there is a choice.

| | In a project | In a module |
|---|---|---|
| Classes | `app/Resources`, `app/Actions`, … | `src/Resources`, `src/Actions`, … |
| Pages | `resources/js/noerd/pages/{app}/` | `resources/js/pages/` |
| Routes | `routes/web.php` | `routes/{module}-routes.php` |
| YAML | `app-configs/{app}/` | `app-configs/{app}/` of the module and of the project |

After a command that wrote a page, run `npm run build`, or keep `npm run dev` running.

### Your Own Stubs

Publish the templates of the generators to change what they write:

```bash
php artisan vendor:publish --tag=noerd-stubs
```

They are copied to `stubs/noerd/`. Delete those you do not change. The list and detail YAML of
`noerd:make-resource` and the settings YAML come from the columns of the table and have no template.

### noerd:make-resource

Generates everything a model needs to be shown: the [resource](resources.md) class, the YAML and the page of the
[list](list-view.md) and of the [form](detail-view.md), a route line and a navigation entry.

```bash
php artisan noerd:make-resource Customer --app=sales
php artisan noerd:make-resource "Acme\Inventory\Models\Item" --app=inventory
```

| Argument / option | What it does |
|---|---|
| `model` | The model, by its short or full name |
| `--app=` | The app |

The model and its table must exist, because the fields come from the columns:

| Column | Field in the form | Column in the list |
|---|---|---|
| `string`, `char` | `text` | `text` |
| `text`, `mediumText`, `longText` | `textarea` | `text` |
| `boolean` | `checkbox` | `bool` |
| Integers, `decimal`, `float`, `double` | `number` | `number` |
| `date` | `date` | `date` |
| `dateTime`, `timestamp` | `datetime` | `datetime` |
| `time` | `time` | `time` |
| `json` | None | None |

- `id`, `tenant_id`, the timestamps, hidden attributes of the model and columns named like a secret, such as `api_token`, are left
  out.
- A column such as `customer_id` becomes a [relation field](custom-fields.md#relation-fields) when a type for it is registered.
- A field is required when its column is not nullable and has no default.
- The list shows at most eight columns.

The YAML opens the screen and [MCP](mcp.md). Activate the commented-out lines `api` and `agent` to open the
[other channels](access.md).

### noerd:make-action

Generates an [action](actions.md), a step that runs as soon as somebody clicks it.

```bash
php artisan noerd:make-action CloseCustomer --resource=customer
```

| Argument / option | What it does |
|---|---|
| `name` | The name of the class |
| `--resource=` | The resource it belongs to, by its key. Required |
| `--without-record` | The action runs without a record, for example for the whole list |
| `--app=` | The app whose folder takes the class |

### noerd:make-dialog

Generates a [dialog](actions.md), a step that asks for input first: the class and its YAML. A dialog without a resource also gets
a route line and a navigation entry.

```bash
php artisan noerd:make-dialog BlockCustomer --resource=customer
php artisan noerd:make-dialog OnboardCustomer --app=sales
```

| Argument / option | What it does |
|---|---|
| `name` | The name of the class |
| `--resource=` | The resource it belongs to, by its key |
| `--without-record` | The dialog runs without a record of the resource |
| `--app=` | The app whose folder takes the files |

### noerd:make-lookup

Generates a [lookup](actions.md#lookups), a value a screen or a program reads and that changes nothing.

```bash
php artisan noerd:make-lookup OpenInvoiceCount --resource=customer
```

| Argument / option | What it does |
|---|---|
| `name` | The name of the class |
| `--resource=` | The resource it belongs to, by its key. Required |
| `--without-record` | The lookup reads without a record |
| `--app=` | The app whose folder takes the class |

### noerd:make-settings

Generates a [settings page](settings-page.md) for a model with one row per tenant: the YAML, the page, a route line and a
navigation entry.

```bash
php artisan noerd:make-settings SalesSettings --app=sales
```

| Argument / option | What it does |
|---|---|
| `model` | The model. It must implement `TenantSingletonContract` |
| `--app=` | The app |
| `--with-class` | Also writes a class, for rules and steps the YAML cannot express |

### noerd:make-dashboard

Generates the [dashboard](dashboards.md) of an app: the class, the YAML, the page, the route `{app}` and a navigation entry.
A new app gets its dashboard from `noerd:make-app` or `noerd:make-module`, so you rarely need this.

```bash
php artisan noerd:make-dashboard --app=sales
```

| Option | What it does |
|---|---|
| `--app=` | The app |

### noerd:make-custom-page

Generates a [custom page](custom-pages.md): the class, the YAML, the page, the route `{app}.{name}` and a navigation entry.

```bash
php artisan noerd:make-custom-page sales-report --app=sales
```

| Argument / option | What it does |
|---|---|
| `name` | The name with hyphens |
| `--app=` | The app |

### noerd:make-collection

Asks for the fields of a [setup collection](setup-collections.md) and writes its YAML. It does not work with
`--no-interaction`.

```bash
php artisan noerd:make-collection
```

| Argument / option | What it does |
|---|---|
| `name` | The name with underscores, such as `customer_groups` |

### noerd:make-theme

Generates a [form theme](themes.md) as a copy of the look of the default theme.

```bash
php artisan noerd:make-theme acme
php artisan noerd:make-theme acme --module=inventory
```

| Argument / option | What it does |
|---|---|
| `name` | The name with hyphens |
| `--module=` | Writes the theme into this module instead of the project |

### noerd:make-module

Generates a [module](creating-modules.md) with an app of its own.

```bash
php artisan noerd:make-module inventory --vendor=acme --title="Inventory" --icon=package
```

| Argument / option | What it does |
|---|---|
| `name` | The name, with letters, digits and hyphens |
| `--vendor=` | The vendor of the package `{vendor}/{name}`, by default the one of your project |
| `--title=` | The title of the app, by default the name |
| `--icon=` | A [Lucide icon](https://lucide.dev/icons). Required with `--no-interaction` |
| `--no-hints` | Does not print the next steps |
