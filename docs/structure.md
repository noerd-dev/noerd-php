# Directory Structure

An app of noerd consists of PHP classes, YAML files and, where you need them, React pages. This page shows where each of
them lives, in a project and in a module. The generators put every file in its place, so you rarely create one by hand.

## In a Project

A small sales app in a Laravel project:

```
app/
├── Actions/                    steps beyond create, update and delete
├── CustomPages/                pages of your own design
├── Dashboards/                 the start page of an app
├── Dialogs/                    steps that ask for input
├── Lookups/                    values that are looked up or calculated
├── Models/
├── Resources/                  one class per type of record
└── Settings/                   rules of a settings page, only when it needs some
app-configs/
├── sales/                      one folder per app
│   ├── navigation.yml
│   ├── custom/
│   ├── dashboards/
│   ├── details/                the forms
│   ├── dialogs/
│   ├── lists/
│   └── settings/
├── setup/                      the setup area and the setup collections
├── profile/                    the navigation of the profile
└── quick-menu.yml              the buttons of the top bar
config/noerd.php
lang/                           translations, for example de.json
resources/
├── css/noerd.css               the stylesheet of noerd
└── js/noerd/
    ├── app.tsx                 the entry of the frontend
    ├── fields/themes/          form themes of your own
    └── pages/sales/            pages you changed or designed
routes/web.php                  one line per screen
```

noerd finds the classes in `Actions`, `CustomPages`, `Dashboards`, `Dialogs`, `Lookups` and `Resources` by itself,
subfolders included. You register nothing.

## Files Are Found by Name

Classes and YAML files belong together by their names:

| Class | YAML |
|---|---|
| Model `Customer` of a resource | `lists/customers-list.yml` and `details/customer-detail.yml` |
| Dialog `SendInvoice` | `dialogs/send-invoice-dialog.yml` |
| Dashboard `SalesDashboard` | `dashboards/sales-dashboard.yml` |
| Settings `SalesSettings` | `settings/sales-settings.yml` |
| Custom page `CustomerFile` | `custom/customer-file.yml` |

An action and a lookup have no YAML of their own. The screen that shows their button names them.

A page is named after its YAML: `customers-list.yml` of the app `sales` is drawn by `pages/sales/CustomersList.tsx`. Lists,
forms, settings and dashboards work without that file, see [Pages & Routes](pages.md).

Give a class another file with `$listYaml` and `$detailYaml` (a resource) or `$yaml` (every other class).

## In a Module

A [module](creating-modules.md) is a Composer package with the same structure. Local modules live in `app-modules/`:

```
app-modules/sales/
├── app-configs/
│   ├── sales/                  the YAML files, as in a project
│   └── stubs/                  the migration that registers the app
├── composer.json
├── database/                   migrations, factories and demo seeders
├── resources/
│   ├── boost/                  guideline and skills for coding assistants
│   ├── js/
│   │   ├── noerd-module.ts     what the module adds to the frontend
│   │   ├── fields/             field types of its own
│   │   └── pages/
│   └── lang/                   de.json, es.json, fr.json
├── routes/sales-routes.php
├── src/
│   ├── Actions/ … Settings/    the same folders as in app/
│   ├── Commands/               the install and the update command
│   ├── Data/                   objects that carry values
│   ├── Helpers/                static helper classes
│   ├── Providers/
│   └── Services/               classes that do the work, named {Name}Service
└── tests/
```

## Two Copies of a YAML File

A module ships its YAML files, and its install command copies them into `app-configs/` of the project. **The copy in the
project counts**, as a whole file. That is how a project changes a list of a module without touching the package.

So while you develop a module, make a change in both copies. The generators write both, and `php artisan noerd:lint`
reports where `apps:`, `access:` and `channels:` differ. When a module is updated, `noerd:update-{module}` asks before it
overwrites a file you changed.
