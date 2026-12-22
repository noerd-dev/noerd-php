# Access & Channels

Every screen of noerd says at the top of its YAML file who may use it and where it exists. "Where" matters because a list
is more than a page in the browser: the same records can be offered to other programs, to an assistant such as Claude and
to your own AI agents.

You write both down in a few lines:

```yaml
# app-configs/sales/lists/customers-list.yml
title: Customers
apps:
  - SALES
channels:
  - screen
  - mcp
```

- `apps:` lets everybody in who may use the app `SALES`. Instead of an app or together with it, `access:` can name a group
  of people, such as the administrators.
- `channels:` offers the list in the browser (`screen`) and to assistants (`mcp`). The [REST API](rest-api.md) and agents
  do not see it.

A file that does not say who may use it, or where it exists, is open to nobody. The generators write both, so you only
change them.

These lines decide whether a screen exists for a person at all. What the person may then do with a record, such as
creating or deleting it, is decided by their [permissions](permissions.md).

## Who May Use a Screen

Name the apps, a group of people, or both:

| In the YAML | Who may use the screen |
|---|---|
| `apps:` with one or more apps | Everybody who may use at least one of them: the [tenant](tenants.md) has the app and the person may open it |
| `access: admin` | The administrators of the tenant |
| `apps:` and `access: admin` | The administrators of the tenant, if they may use one of the apps |
| `access: members` | Everybody who belongs to the tenant, whatever apps they have |
| `access: profile` | Every signed-in person, for their own data. Only for a [custom page](custom-pages.md#pages-of-the-person) |

A settings page for administrators of the sales app reads like this:

```yaml
# app-configs/sales/settings/sales-settings.yml
title: Sales Settings
apps:
  - SALES
access: admin
channels:
  - screen
```

`access: members` and `access: profile` stand alone, because an app next to them would contradict them.

The rule holds on every channel. A person who may not open the list in the browser cannot read it over the REST API or
MCP either, and the navigation leaves out entries that lead to pages the person may not use. In the browser the answer
depends on the reason:

| The person | Sees |
|---|---|
| is not signed in | The login |
| belongs to no tenant | A page that says so |
| may not use the app, or the tenant does not have it | 403, with the name of the app |
| is no administrator and the page is for administrators | 403 |
| opens a page whose file does not name `screen` | 404 |

### Views and Dialogs

A [view of a list](list-view.md#multiple-list-views), such as `customers-list--mcp.yml`, takes over `apps:` and `access:`
from its list and does not name them itself.

The [dialog](actions.md) of a resource is guarded by the screen that offers it. Name `apps:` or `access:` in the dialog
YAML only to narrow it further. A [dialog without a resource](actions.md#a-dialog-without-a-resource) has no screen above
it, so its YAML must name them.

## Where a Screen Exists

`channels:` takes any of these four:

| Channel | Who works there | What it offers | More |
|---|---|---|---|
| `screen` | People in the browser | The pages with their buttons and dialogs | [Pages & Routes](pages.md) |
| `api` | Other programs | The records of a list and a form: list, read, create, update, delete | [REST API](rest-api.md) |
| `mcp` | People with an assistant | Records, the steps the screens name, settings and the tools of custom pages | [MCP](mcp.md) |
| `agent` | Your own AI agents | Records, steps and settings, as far as you register them for the agent | [AI Agents](agents.md) |

Each channel is opened by its own line. `mcp` does not open `agent`, and a file without `screen` is no page.

The REST API works with records only. It never runs an [action, a dialog or a lookup](actions.md), and it knows neither
settings nor custom pages. A dashboard exists on the screen alone.

The generators open what most projects want and leave the rest commented out:

| Generated file | Open | Commented out |
|---|---|---|
| List and form of a resource | `screen`, `mcp` | `api`, `agent` |
| Settings | `screen`, `mcp` | |
| Dialog | `screen` | `mcp` |
| Custom page, dashboard | `screen` | |

### Which File Decides

A resource has two files, and each one opens its own part. If you add `api` to the list only, a program can list the
customers but cannot read or change one.

| What somebody does | The file that decides |
|---|---|
| Lists or counts records | The list YAML |
| Reads, creates, updates or deletes a record | The detail YAML |
| Opens or saves settings | The settings YAML |
| Opens a custom page or runs one of its tools | The custom YAML |
| Runs a dialog without a resource | Its dialog YAML |

A few cases are worth knowing:

- **Actions, dialogs and lookups** exist on the channels of the screen that names them. A dialog also needs the channel in
  its own YAML. Most steps work on a record, so `apps:` and `access:` of the detail YAML decide who may run them. For a
  lookup without a record and a step with `$permission = Operation::List` it is the list YAML.
- **A resource without a form** is read and deleted where its list is open. Nothing can write it.
- **A list with `enableBulkDelete: true`** offers the delete on its channels, even where the form is closed.

If a file exists in the project and in a module, only the project's copy is read, see
[Directory Structure](structure.md). A channel you remove there stays closed, whatever the module's copy says.

### One Step on Fewer Channels

Every button of an open screen is offered on every channel of its file that can run steps. To close a single one, give the
entry `channels:` of its own:

```yaml
# app-configs/sales/lists/customers-list.yml
channels:
  - screen
  - mcp
bulkActions:
  - label: Archive
    action: archive_customer
    channels:
      - screen
lookups:
  - sum_open_invoices
  - lookup: find_duplicate_customers
    channels:
      - mcp
```

Here people archive customers in the browser, and an assistant cannot. `find_duplicate_customers` is a tool for the
assistant alone.

This works for the buttons of a form and a list, the row menu, `bulkActions:`, `relations:` and `lookups:`. The entry can
only take channels away: a channel the file does not name stays closed.

A step in the [quick menu](shell.md#quick-menu) is open on the screen and over MCP. For agents its entry has to name
`agent`.

Some steps cannot work everywhere, for example one that needs the browser session. That is a property of the step and
stands in its class:

```php
use Noerd\Resources\ResourceContext;

protected ?array $channels = [ResourceContext::SCREEN];
```

### A File for One Channel Only

Sometimes assistants need something no person looks at: other columns, or a lookup no page shows. Add a view of the list
that names only their channel:

```yaml
# app-configs/sales/lists/customers-list--mcp.yml
title: Customers for assistants
channels:
  - mcp
lookups:
  - find_duplicate_customers
columns:
  - field: name
  - field: email
  - field: revenue
```

The view does not appear in the browser. The list itself can stay closed for `mcp`.

### Opening a Screen for Agents

An [agent](agents.md) works in the background and asks nobody. An action that asks "Are you sure?" in the browser runs at
once. Open the channel `agent` file by file, for the screens a job really needs. What the agent gets is further limited by
the tools you register for it and by the permissions of its account. Custom pages and dialogs without a resource are not
offered to agents.

### What a Channel Offers: `noerd:channels`

`php artisan noerd:channels` shows what every client can do, read from the YAML files:

```bash
php artisan noerd:channels --resource=customer
```

```
┌──────────┬───────────────────┬────────┬─────┬───────┬─────┐
│ Resource │                   │ Screen │ API │ AGENT │ MCP │
├──────────┼───────────────────┼────────┼─────┼───────┼─────┤
│ customer │ list              │ ✓      │ ✓   │ –     │ ✓   │
│          │ get               │ ✓      │ ✓   │ –     │ ✓   │
│          │ create            │ ✓      │ ✓   │ –     │ ✓   │
│          │ update            │ ✓      │ ✓   │ –     │ ✓   │
│          │ delete            │ ✓      │ ✓   │ –     │ ✓   │
│          │ describe          │ –      │ –   │ –     │ ✓   │
│          │ options           │ –      │ –   │ –     │ ✓   │
│          │ deselect_customer │ ✓      │ –   │ –     │ –   │
│          │ select_customer   │ ✓      │ –   │ –     │ –   │
└──────────┴───────────────────┴────────┴─────┴───────┴─────┘
```

This list and form are open on `screen`, `api` and `mcp`. `describe` and `options` are helper tools for assistants, and the
last two rows are actions that need the browser. The columns for MCP and agents appear once their packages are installed.

With `-v` you see the calls instead of the check marks, for example `GET api/resources/customers` and `list_customers`.
Settings, custom pages, dialogs without a resource and the tools of modules follow after the resources.

To check what one person gets, name them:

```bash
php artisan noerd:channels --user=jane@example.com --tenant=3
```

Now the table holds only what Jane may do in that tenant. Without `--tenant` it is the tenant she has selected. All options
are listed under [Commands](commands.md#noerdchannels).

`php artisan noerd:lint` finds the mistakes: a file that names no channel or nobody who may use it, an unknown app or
channel, `api` on a step, or a button that leads to a page no channel shows.

## Routes of Your Own

`Route::noerd()` needs only the group `noerd`, because the YAML already says who may use the screen:

```php
use App\Resources\CustomerResource;

Route::middleware('noerd')->group(function (): void {
    Route::noerd('sales/customers', CustomerResource::class);
});
```

A controller of your own has no YAML. Protect it with a middleware:

```php
Route::middleware(['noerd', 'noerd.app:sales'])->group(function (): void {
    Route::get('sales/price-list', PriceListController::class)->name('sales.price-list');
});
```

`noerd.app:sales` lets everybody in who may use the app. `noerd.setup` lets administrators and super admins in. See
[Protecting Your Own Routes](auth.md#protecting-your-own-routes) for the other ones.

> **Warning:** With `noerd` alone, every signed-in person of every tenant can open the route, whatever apps they have.

### Routes That Write

Changing a record belongs in a resource, an action or a tool of a custom page. Only then can other channels offer it, and
`noerd:channels` shows it. `noerd:lint` therefore warns about any other route behind the login that writes.

Some routes write for a different reason, such as remembering which columns a person folded. Name that reason:

```php
use Noerd\Enums\OutsideChannels;

Route::post('sales/board/columns', StoreBoardColumnsController::class)
    ->name('sales.board.columns')
    ->outsideChannels(OutsideChannels::Shell);
```

For a whole group, pass it as metadata:

```php
Route::group(['metadata' => OutsideChannels::AppApi->metadata()], function (): void {
    // ...
});
```

| Reason | For |
|---|---|
| `OutsideChannels::Account` | The person's own account: sign-in, password, profile |
| `OutsideChannels::Administration` | Memberships, apps, permissions |
| `OutsideChannels::Shell` | What surrounds the pages: the selected tenant or language, uploads, view state |
| `OutsideChannels::AppApi` | The API of an app of its own, such as a mobile app |
| `OutsideChannels::Webhook` | A call from another system |

`php artisan noerd:channels --outside` lists these routes by reason.

## A Channel of a Package

This section is for package authors. A package that serves a channel, as noerd/mcp-php does with `mcp`, tells the catalog
behind `noerd:channels` how its calls are named:

```php
use Noerd\Resources\Operation;
use Noerd\Resources\Resource;
use Noerd\Resources\ResourceAction;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceLookup;
use Noerd\Services\ChannelCatalogService;

$this->app->make(ChannelCatalogService::class)->name(
    ResourceContext::MCP,
    fn (Resource $resource, Operation|ResourceAction|ResourceLookup $what): string => $this->toolName($resource, $what),
);
```

| Method | What it adds |
|---|---|
| `name($channel, $namer)` | The calls of a resource |
| `nameCustom($channel, $namer)` | The tools of a custom page; the closure gets the page and the tool |
| `nameDialog($channel, $namer)` | A dialog without a resource; the closure gets the dialog |
| `extend($channel, $calls)` | Further calls; the closure gets the person and the tenant id, both may be null, and returns `Noerd\Data\ChannelCall` objects |
| `restrict($channel, $allows)` | A limit per person; the closure gets the call, the person and the tenant id, and returns a boolean |
