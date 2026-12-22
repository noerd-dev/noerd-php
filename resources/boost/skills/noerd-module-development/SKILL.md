---
name: noerd-module-development
description: "Use this skill when creating a new Noerd module or tenant app, or when touching module-level plumbing: the noerd:make-app / noerd:make-module scaffolders, the mandatory noerd:install-{module} / noerd:update-{module} commands, the ServiceProvider and its registration hooks, routes (Route::noerd: one line per screen class — a resource (its list and form), settings, a dashboard, a custom page whose #[Tool] methods the page calls), the frontend registration (noerd-module.ts: pages, field elements, icons, shell entries), app-configs (lists/details/dialogs/settings/custom/dashboards/navigation.yml and the rule to keep project and module copies in sync), navigation entries and Lucide icons, quick-menu entries, JSON translations (English keys, de/es/fr.json), project-specific fields via custom_attributes, module independence, and shipping agent guidelines (Boost guideline, AGENTS.md) with the module. Triggers on 'create a module/app', 'add a page/dashboard', 'add a navigation entry', 'install/update command', 'project-specific field', 'module structure'."
license: MIT
metadata:
  author: noerd
---

# Noerd Module Development

A module is a Composer package `{vendor}/{module}` under `app-modules/{module}/` (namespace
`{Vendor}\{Module}`, requiring `noerd/framework`) that ships a tenant app: resources
(classes), routes (one `Route::noerd()` line per screen class), models and migrations, the YAML of its lists, forms and
navigation, what it adds to the frontend, translations, tests and an install/update command.
Hard rules: `noerd/framework` Boost guideline. Docs: `vendor/noerd/framework/docs/creating-modules.md`,
`make-app.md`, `resources.md`, `navigation.md`, `pages.md`, `dashboards.md`,
`custom-pages.md`, `module-commands.md`, `shell.md`, `commands.md`.

## 1. Scaffold

```bash
php artisan noerd:make-app --module          # asks title, name, vendor, Lucide icon; scaffolds, registers with Composer, installs
                                             # (the tenants of the assignment migration are the only question)
# or step by step:
php artisan noerd:make-module inventory --vendor=acme --title=Inventory --icon=box   # without --vendor: the project's own
composer update acme/inventory
php artisan noerd:install-inventory          # scripted: --no-interaction --migrate --tenant=all (or --tenant=1 --tenant=Acme);
                                             # --tenant writes the migration that assigns the app, --migrate runs it
npm run build                                # the host loads the module's resources/js/noerd-module.ts
```

The scaffold is the plumbing and a dashboard, no model:

```
app-modules/{module}/
├── app-configs/{module}/            # lists/, details/, settings/, custom/, dashboards/, navigation.yml
├── app-configs/stubs/add_{module}_tenant_app.php.stub   # published by the install command
├── database/{migrations,factories,seeders}/
├── resources/boost/guidelines/core.blade.php   # the module's agent rules (Boost)
├── resources/js/noerd-module.ts # what the module adds to the frontend
├── resources/js/{pages,fields}/ # Inertia pages `{module}/{Name}`, field elements `{module}::{name}`
├── resources/lang/{de,es,fr}.json   # English key → translation
├── routes/{module}-routes.php       # ['noerd']: Route::noerd('{module}', {Module}Dashboard::class) — apps: / access: are in the YAML
├── src/Dashboards/                  # {Module}Dashboard (the cards of the start page; dashboards/{module}-dashboard.yml)
├── src/{Commands,Models,Providers}/          # later src/Services/, src/Helpers/
├── src/{Resources,Actions,Dialogs,Lookups,CustomPages}/
├── tests/Feature/ModuleBoundaryTest.php
├── AGENTS.md + CLAUDE.md
└── composer.json
```

No `resources/views`. Keep this layout — no new base folders.

## 2. Add what the app shows

All generators detect a module app (`app-modules/{app}/composer.json`) and write into it — a class
into `src/`, the route into `routes/{app}-routes.php`, a page into `resources/js/pages`, YAML
and navigation into BOTH copies.

| What | Command | Writes |
|---|---|---|
| A list + form of a model | `noerd:make-resource Item --app={module}` (after model + migration) | resource class, `ItemsList.tsx` + `ItemDetail.tsx`, `Route::noerd('{module}/items', ItemResource::class)`, list/detail YAML, navigation entry |
| A custom page | `noerd:make-custom-page stock-report --app={module}` | `src/CustomPages/StockReport.php` (`props()`), `custom/stock-report.yml`, `StockReport.tsx`, `Route::noerd('{module}/stock-report', StockReport::class)`, navigation entry |
| A procedure without a resource | `noerd:make-dialog {Name} --app={module}` | `src/Dialogs/{Name}.php` without `$resource`, `dialogs/{name}-dialog.yml` (`apps:`, `channels:`, fields), `Route::noerd('{module}/{name}', {Name}::class)` — page `noerd/Dialog`, MCP tool `{name}` —, navigation entry |
| The dashboard | `noerd:make-dashboard --app={module}` (the scaffold has it) | `src/Dashboards/{Module}Dashboard.php`, `dashboards/{module}-dashboard.yml`, `{Module}Dashboard.tsx`, `Route::noerd('{module}', {Module}Dashboard::class)` (route `{module}`) |

`Route::noerd('{uri}', {Class}::class)` names a class, imported at the top of the route file — a
resource (its list and its form), settings (the model, or its class), a dashboard in
`src/Dashboards/`, a custom page in `src/CustomPages/` — and registers its routes; the pages are named
after its YAML (`Services\ScreenResolverService::ofClass()`). Anything else stops the boot. What falls out of list,
detail and dialog is a custom page: `noerd:make-custom-page` writes its class, its custom YAML, its page
and its `Route::noerd()` line; `props()` reads through the `ResourceGateway`, and what the page does
are the methods of the class marked `#[Tool]` (`useCustomPage()` in the page and MCP alike). The line of a resource gives `{module}.items.index|create|store|show|edit|update|destroy`
with the numeric parameter `{modelId}`, plus `.bulk`, `.type-dialog`, `.action`,
`.dialog` and `.changed`; `->name('…')` sets another name base, `->middleware()` and `->where*()`
reach every route of the line, `->except([...])` / `->only([...])` leave routes out (a read-only
log: `->except(['create', 'store', 'edit', 'update', 'destroy', 'changed'])`).

Lists and forms: `noerd-list-development`, `noerd-detail-development`; dialogs:
`noerd-modal-development`. A resource has no YAML of its own: its class and the
screens it names are the contract, `channels:` of each list and detail says where that file exists
(`screen`, `api`, `mcp`, `agent`; left out: nowhere).

**Dashboard** — titled rows of cards, a class in `src/Dashboards/` with its YAML
`dashboards/{module}-dashboard.yml` (found by the class name; `title`, `apps:` / `access:`,
`channels:` with `screen` only, and the cards in `sections:`, each with an optional `text` and buttons (`actions:`); without the YAML it answers 404), drawn by its
page `{Module}Dashboard.tsx` (named after the YAML) around `<NoerdDashboard dashboard={dashboard}>`
(its `children` stand above the sections):

```yaml
# app-configs/inventory/dashboards/inventory-dashboard.yml
title: Inventory
apps:
  - INVENTORY
channels:
  - screen
sections:
  - title: Stock
    cards:
      - title: Items
        icon: box
        route: inventory.items.index
        count:
          resource: inventory_item
      - title: New item
        icon: plus
        route: inventory.items.create
        in: modal
```

```php
// An empty class is enough; sections() only adds figures the YAML cannot state.
final class InventoryDashboard extends Dashboard
{
    public function __construct(private readonly StockService $stockService) {}

    public function sections(Request $request): array
    {
        return [
            DashboardSection::make('Stock', [
                DashboardCard::make('Stock value')->icon('euro')->value(fn(): float => $this->stockService->value()),
            ]),
        ];
    }
}
```

A card whose route is not registered is left out, a section without cards as well.

## 3. The service provider

```php
class InventoryServiceProvider extends NoerdModuleServiceProvider
{
    protected string $moduleKey = 'inventory';          // routes/inventory-routes.php, translations, migrations

    protected array $commands = [InventoryInstallCommand::class, InventoryUpdateCommand::class];

    protected array $configs = ['inventory'];           // config/inventory.php, merged + published

    protected function relationFields(): array          // `type: itemRelation` of a detail YAML
    {
        return ['itemRelation' => RelationFieldDefinition::model(listRoute: 'inventory.items.index', detailRoute: 'inventory.items.edit', modelClass: Item::class)];
    }

    protected function fieldTypes(): array              // `type: colorSwatch` → element inventory::color-swatch
    {
        return ['colorSwatch' => FieldTypeDefinition::element('inventory::color-swatch')];
    }

    protected function bootModule(): void
    {
        // An entry of the quick menu (shown when the person may use INVENTORY)
        $this->app->make(ShellRegistry::class)->quickMenu('inventory.scanner', fn(): array => [
            'url' => LinkResolver::url('inventory.scanner'),
        ], ['INVENTORY']);
    }
}
```

Also available: `registerModule()` (bindings), `picklists()` (the providers behind `options:` with `picklist:`),
`resourceExtensions()` (fields and actions the module adds to a resource of another module),
`routeFiles()`. Resources and actions need no registration: the classes
in `src/Resources/`, `src/Actions/`, `src/Dialogs/`, `src/Lookups/`, `src/Dashboards/` and `src/CustomPages/`,
subfolders included, are found by themselves, and so are settings by their route line.

## 4. The frontend registration — `resources/js/noerd-module.ts`

```ts
import type { NoerdModuleApi } from '@noerd/react/runtime'
import AppIcon from './icons/app'
import Scanner from './shell/Scanner'

export default function registerInventory(api: NoerdModuleApi): void {
    api.pages.registerGlob(import.meta.glob('./pages/**/*.tsx'), { prefix: 'inventory' })          // inventory/{Name}
    api.fields.registerGlob(import.meta.glob('./fields/**/*.tsx'), { prefix: 'inventory' }) // inventory::{name}
    api.shell.register('inventory.scanner', Scanner)        // the quick-menu entry of the same key
    api.icons.register('inventory::icons.app', AppIcon)     // only when no Lucide icon fits
}
```

The host's `resources/js/noerd/app.tsx` loads `vendor/*/*/resources/js/noerd-module.ts`. The server only ever names a page, an element or a key —
never a file. After a change below `resources/js/` run `npm run build`.

The pages, field elements and shell entries of a module build their controls from
`@noerd/react/components/ui` — `ActionMenu`, `Popover`, `ChoiceMenu`, `ChoiceControl`,
`ChoiceMultiple`, `TabBar`, `InputControl`, `CheckboxControl`, `Toggle`, `Button`, `HelpTooltip`
(`docs/ui-parts.md`). A module never imports `@ui-sdk/*` (it is no dependency of the module) and
never hand-rolls a dropdown, popover, tooltip, click-outside handler or focus handling.

## 5. Mandatory install + update commands

- `noerd:install-{module}` — extends `Illuminate\Console\Command`, uses
  `Noerd\Commands\Concerns\HasModuleInstallation`, implements `getModuleName()`, `getModuleKey()`,
  `getAppIcon()` (`lucide:{name}`), `getAppRoute()`, `getSourceDir()` (`getDefaultAppTitle()` defaults to
  the module name). No `handle()`, no options of its own: the trait runs the installation and
  declares `--force`, `--migrate`, `--build`, `--scaffold`, `--reset-navigation` and
  `--tenant=` (id, name or `all`, repeatable). The app reaches tenants only through the migration it writes
  (`9001_…`, tenants by name or `all`) — asked interactively, written without asking for
  `--tenant` (the only way a non-interactive run writes it). Later changes:
  `noerd:assign-apps-to-tenant --tenant=all --apps=INVENTORY --migration` (or without
  `--migration`, at once); tenants come and go with `noerd:make-tenant` / `noerd:delete-tenant`.
- `noerd:update-{module}` — a subclass with only its signature and description.
  `noerd:update-all` discovers it by name; a missing one silently drops the module.
- Declare, never code: `getConfigFiles()`, `getRequiredModules()` (`['SALES' => 'noerd:install-sales']`
  — installed first and assigned along), `ensureModuleSetup()` for idempotent steps on install AND
  update (`ensureQuickMenuButton(['key' => 'inventory.scanner', 'apps' => ['INVENTORY']])` — with
  `'actions' => [['resource' => …, 'action' => …]]` for the actions the button runs,
  `ensureSetupNavigation()`, `ensureProfileNavigation()`, `ensureAppNavigation()`, seeds). No own copy loop, migration
  prompt or `exec('composer …')`.
- The tenant app is registered only by the published stub migration: name = UPPERCASE module key
  (`INVENTORY`), icon = `getAppIcon()`, route = the dashboard. Never write the `noerd_apps` row by
  hand; gates and test fixtures compare the name exactly.
- A support module (no tenant app) uses `Noerd\Commands\Concerns\InstallsNoerdModule` with
  `getModuleName()` only.

## 6. YAML configs — always two copies

| What | Module template | Installed project copy |
|---|---|---|
| lists | `app-modules/{module}/app-configs/{app}/lists/{entities}-list.yml` | `app-configs/{app}/lists/` |
| details | `…/details/{entity}-detail.yml` | `app-configs/{app}/details/` |
| settings | `…/settings/{name}.yml` | `app-configs/{app}/settings/` |
| navigation | `…/navigation.yml` | `app-configs/{app}/navigation.yml` |

Change BOTH. Block-style YAML only. A YAML names routes, never components. Navigation:

```yaml
blocks:
  - title: Overview
    entries:
      - title: Items
        route: inventory.items.index
        icon: box
        newRoute: inventory.items.create   # the "+": the form of a new record above the page
  - title: Settings
    icon: settings
    submenu: true                               # one entry that opens the block as a sub-navigation
    entries:
      - title: General
        route: inventory.settings
        icon: sliders-horizontal
```

## 7. Translations

English text IS the key (`__('Invoice')`, YAML `label: Invoice`, `__()` of
`@noerd/react/runtime` in a page); `resources/lang/{de,es,fr}.json` translate it (`"Invoice": "Rechnung"`), all
three with the same keys (`assertTranslationsComplete()`). The JSON namespace is flat across modules — never the same key with
a different translation.

## 8. Project-specific fields → `custom_attributes`

Never change module code or the module's YAML template for one project's fields. The module ships
the nullable JSON column `custom_attributes` in its tables, `NoerdModel` casts it, and the project's
installed YAML copy shows the key: `field: custom_attributes.my_key`, in a form and in a list. The
resource accepts every key of `custom_attributes` a layout binds.

## 9. Independence

No `use` of another optional module's classes, pages or YAML — guarded by the generated
`tests/Feature/ModuleBoundaryTest.php` (`assertModuleBoundary(dirname(__DIR__, 2))`; tolerated
integrations and forbidden namespaces are declared in `composer.json` under `extra.noerd.boundary`,
with the reason). The same test fails on a custom page that calls a model or `DB::` past the gateway. Tests, fixtures (`tests/Traits/`, built on
`actingAsNoerdUserForApp()`), factories, seeders and migrations live inside the module. Seeders
are demo data only — one `Noerd\Database\Seeders\TenantDemoSeeder` per business model, named in `$seeders`
of the provider and run by the host's `DatabaseSeeder`; data
an installation needs comes by migration plus the `TenantAppAssigned` listener. Models use
`$guarded`, never `$fillable`. Amounts, numbers and dates are formatted by the core
(`CurrencyHelper`, `FormatHelper`, list column types), never by hand — see `docs/formatting.md`.

## 10. Agent-readable guidelines for the module

- `resources/boost/guidelines/core.blade.php` — the module's rules (purpose, resources, routes,
  commands, test call). Rendered by Boost: wrap literal `{{ }}` / `@` in `@verbatim`.
  `noerd:install-{module}` / `noerd:update-{module}` register the package in `boost.json` and run
  `boost:update`.
- `AGENTS.md` (+ `CLAUDE.md` containing `@AGENTS.md`) — contributor workflow for the module repo.
- Keep both current when the module gains features.

## Done when

- [ ] `noerd:install-{module}` AND `noerd:update-{module}` exist and are registered
- [ ] every list and form is a resource with its route line, no controller; pages registered in `noerd-module.ts`
- [ ] YAML in both locations, navigation with Lucide icons, `{de,es,fr}.json` updated
- [ ] no cross-module dependency, tests/migrations inside the module
- [ ] Boost guideline + AGENTS.md of the module reflect the change
- [ ] Pest tests green, `vendor/bin/pint --dirty --format agent` run, `npm run build` run
