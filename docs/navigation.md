# Navigation

Every app has a sidebar, and a YAML file describes it: `app-configs/{app}/navigation.yml`.
[`noerd:make-app`](make-app.md) creates the file, and the generators offer to add an entry for each list, settings page or
custom page they make. From then on the file is yours. Reorder the entries, group them and rename them as you like.

This is the navigation of a small sales app:

```yaml
# app-configs/sales/navigation.yml
blocks:
  - title: Overview
    entries:
      - title: Dashboard
        route: sales
        icon: house
  - title: Sales
    entries:
      - title: Customers
        route: sales.customers.index
        icon: users
        newRoute: sales.customers.create
      - title: Invoices
        route: sales.invoices.index
        icon: receipt
        newRoute: sales.invoices.create
```

A navigation consists of blocks, and a block of entries. The title of a block is a heading, and a person can fold the
block up. Titles are written in English and [translated](languages.md) like every other text.

![The sidebar of an app with its blocks, entries and icons](https://noerd.dev/assets/navigation.png)

## Links

An entry names the route it leads to. The route line of a list gives you `sales.customers.index` for the list and
`sales.customers.create` for the form of a new record (see [Pages & Routes](pages.md)). The entry is highlighted while its
route is the current one.

With `arguments:` you fill the parameters of the route. Everything that is no parameter goes into the query string, so an
entry can open a list with a [filter](list-filters.md) already set:

```yaml
- title: Overdue Invoices
  route: sales.invoices.index
  arguments:
    filter:
      status: overdue
  icon: clock
```

For an address without a route name, use `url:`. An address outside your application needs `in: tab`, which opens it in a
new browser tab:

```yaml
- title: Price List
  url: https://example.com/prices
  in: tab
  icon: globe
```

### Opening an Entry in a Modal

An entry leaves the current page. With `in: modal` its page opens above the current one instead, which suits a short step
such as an import:

```yaml
- title: Import Customers
  route: sales.customer-import
  in: modal
  icon: upload
```

[Modals & Frames](modal.md) explains how the same page works in both places.

### The "+" Button

`newRoute:` adds a small "+" to the entry. It opens the form of a new record above the current page, without a detour
through the list:

```yaml
- title: Customers
  route: sales.customers.index
  icon: users
  newRoute: sales.customers.create
```

The button shows only to a person who may create such a record. An entry with `url:` or `in: modal` has none.

## Counts

An entry can show a figure behind its title, for example the number of overdue invoices:

```yaml
- title: Invoices
  route: sales.invoices.index
  icon: receipt
  count:
    resource: invoice
    filters:
      status: overdue
```

`resource:` is the key of a [resource](resources.md), and `filters:` takes the [filters](list-filters.md) of its list. The
values `$userId` and `$today` stand for the signed-in person and the current date. For a figure that filters cannot
express, name a [lookup](actions.md#lookups) with `lookup:` and `arguments:` instead.

Nothing is shown while the number is zero or the person may not read the records.

## Blocks as Buttons

`displayMode: buttons` draws the entries of a block as larger cards. A "+" is not shown on them:

```yaml
- title: Reports
  displayMode: buttons
  entries:
    - title: Revenue
      route: sales.revenue
      icon: chart-column
    - title: Commissions
      route: sales.commissions
      icon: percent
```

## A Block With a Single Link

A block with a `route:` and no `entries:` is a single entry without a heading:

```yaml
- title: Dashboard
  route: sales
  icon: house
```

## Sub-Navigations

The settings of an app can easily fill the sidebar. Mark their block with `submenu: true`, and the navigation shows one
entry in its place:

```yaml
- title: Settings
  submenu: true
  icon: settings
  entries:
    - title: General
      route: sales.settings
      icon: sliders-horizontal
    - title: Price Groups
      route: sales.price-groups.index
      icon: tag
```

A click slides the sidebar to these entries, with a "Back" link above them. The page itself stays. When the current page
belongs to a sub-navigation, the sidebar opens there right away.

## Generated Navigation Blocks

A block with `source: collections` lists the [setup collections](setup-collections.md) of the installation, one entry per
collection. The setup uses it for its block "Data Management", and you can show the collections in your own app as well:

```yaml
blocks:
  - title: Data
    source: collections
    only:
      - countries
      - units
```

`only:` picks collections by their file name and sets their order. Leave it out to show all of them. The entries are
visible to administrators, and a person who opens one stays in your app. `collections` is the only source there is.

## Icons

`icon:` takes the name of a [Lucide icon](https://lucide.dev/icons), such as `users` or `chart-column`. The same names work
everywhere noerd shows an icon: on the buttons of lists and forms, on relation tiles, on dashboard cards and on the tile of
an app. `noerd:lint` reports a name that does not exist.

To use an icon of your own, write a component that draws the SVG and register it in the `noerd-module.ts` of your module:

```ts
import type { NoerdModuleApi } from '@noerd/react/runtime'
import PalletIcon from './icons/pallet'

export default function registerSales(api: NoerdModuleApi): void {
    api.icons.register('sales::icons.pallet', PalletIcon)
}
```

In YAML you then write `icon: sales::icons.pallet`.

## When an Entry Is Hidden

You do not have to guard the entries yourself. An entry disappears when:

- its route is not registered, for example because an optional module is not installed
- the person may not open the page behind it, because of the `apps:` or `access:` in its YAML (see [Access & Channels](access.md))
- it carries `access: superAdmin` and the person is no [super admin](users.md)
- it names a feature with `showIfFeature:` that is switched off

A block or a sub-navigation without any visible entry disappears too. An entry with `url:` is not checked for access.

A feature is a named switch. noerd brings two of them: `multipleTenants` is on while the application works with several
[tenants](tenants.md), and `accountDeletion` while people may delete their own account. A module adds its own in the service
provider:

```php
protected function features(): array
{
    return [
        'priceGroups' => fn (): bool => (bool) config('sales.price_groups'),
    ];
}
```

```yaml
- title: Price Groups
  route: sales.price-groups.index
  icon: tag
  showIfFeature: priceGroups
```

In a project without a module, call `register()` of `Noerd\Services\FeatureRegistryService` in a service provider. Add
`->middleware('noerd.feature:priceGroups')` to the route as well, and the page answers 404 while the feature is off.

## Setup and Profile Navigation

Two areas belong to no app and have navigation files of their own:

| File | Area |
|---|---|
| `app-configs/setup/navigation.yml` | The setup, open to administrators: tenants, apps, users, languages, system settings and the setup collections |
| `app-configs/profile/navigation.yml` | The account of the signed-in person: profile and password, language, tenants, deleting the account |

They work like the navigation of an app, and `noerd:install` creates both. The YAML of a page decides where it belongs. A
page with `access: admin` opens in the setup, and a [custom page](custom-pages.md) with `access: profile` opens in the
profile area. When an app links a setup page in its own navigation, the person stays in that app.

## Adding Entries From a Module

A module cannot edit these files by hand in every project. Its install command does it, in `ensureModuleSetup()`, which runs
on every install and update:

```php
protected function ensureModuleSetup(): void
{
    $this->ensureSetupNavigation('Administration', [
        'title' => 'Price Groups',
        'route' => 'sales.price-groups.index',
        'icon' => 'tag',
    ]);

    $this->ensureProfileNavigation('My Account', [
        'title' => 'My Sales Targets',
        'route' => 'sales.targets',
        'icon' => 'chart-column',
    ]);

    $this->ensureAppNavigation('hr', 'People', [
        'title' => 'Commissions',
        'route' => 'sales.commissions.index',
        'icon' => 'percent',
    ]);
}
```

The first argument names the block, which is created when it is missing. `ensureAppNavigation()` takes the app before it, so
a module can add its page to an app that knows nothing about it. The page then names that app under its `apps:`.

An entry is recognized by its route. One that is already there stays as it is, in whatever block and under whatever title.
One the project commented out stays out.

## Keeping Your Changes

An update never replaces a navigation you already have. Modules only add the entries that are missing. To start over, run
`noerd:update-{module} --reset-navigation` for the navigation of an app, or `noerd:update --reset-navigation` for the setup
and the profile.

> **Warning:** `--reset-navigation` drops your own entries and their order. Entries that modules added come back when their
> update commands run, for all of them at once with `noerd:update-all`.

The title and the icon of the app itself are not part of the navigation. They are set when the app is created, and an
administrator chooses under **Setup → Apps** which apps a tenant sees in the app bar.

## Reference

### Block Keys

| Key | What it does |
|---|---|
| `title` | The heading of the block |
| `icon` | The icon of a sub-navigation or of a block with a single link |
| `displayMode` | `list` (default) or `buttons` |
| `submenu` | `true` shows one entry that opens the entries of the block |
| `source` | `collections` generates the entries |
| `only` | With `source:`, the entries to show, in this order |
| `route` | Makes a block without `entries:` a single link |
| `entries` | The entries of the block |

### Entry Keys

| Key | What it does |
|---|---|
| `title` | The text of the entry (required) |
| `icon` | A Lucide icon or a registered one |
| `route` | The name of the route it opens |
| `url` | An address instead of a route |
| `arguments` | Parameters of the route and its query string, also used by the "+" |
| `in` | `page` (default) or `modal`, for a `url:` also `tab` |
| `newRoute` | The form the "+" button opens |
| `count` | A figure behind the title: `resource` with `filters`, or `lookup` with `arguments` |
| `showIfFeature` | Shows the entry only while this feature is on |
| `access` | `superAdmin` shows the entry to super admins only |
| `key` | A name for the entry, without an effect of its own |
