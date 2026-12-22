---
name: noerd-list-development
description: "Use this skill when creating or changing a Noerd list (the list page of a resource: lists/*-list.yml, its resource class, its route line Route::noerd() and its page {Entities}List.tsx): new tables/overviews, list columns, search, sorting, column filters, dropdown filters above the list, header actions, a row menu, multi-select/bulk actions, lists narrowed to a parent record, pickers or alternate list views. Triggers on requests like 'add a list for X', 'show Y as a column', 'add a filter/action/bulk delete to the list', 'show the list inside the form', 'open the records as a page'. Applies to every module built on noerd/framework."
license: MIT
metadata:
  author: noerd
---

# Noerd List Development

A noerd list is the list page of a RESOURCE: the resource (a PHP class) holds the
records and the rules, the list YAML lays the list out, a generated page renders it with
`<NoerdList>` of `@noerd/react` (delete the page and the generic list draws the YAML), and ONE route line names the resource class
(`Route::noerd('{app}/things', ThingResource::class)`) — no controller. The server presents everything (`Noerd\Presenters\ListPresenter`)
and sends data only; the page draws it. Hard rules: `noerd/framework` Boost guideline. Docs:
`vendor/noerd/framework/docs/resources.md` first, then `list-view.md`, `list-filters.md`.

## 1. Decide what you are building

| Situation | What to do |
|---|---|
| A new list of a model | `noerd:make-resource {Model} --app={app}` (step 2) |
| The model already has a resource | Change its list YAML and its resource class — never a second resource |
| More columns, search, sort, filters | List YAML + resource fields (step 4) |
| Rows need more than one query can give | The resource class: `applyFilters()`, `searchWord()`, a read-only field (step 5) |
| A list narrowed to a parent record (the addresses of a customer) | `scopes:` in the list YAML + a tab of the parent form (step 6) |
| A list to pick a record from | Nothing: a relation field opens the list with `?select=1` (step 6) |
| A row opens the record to read instead of its form | `openRecord:` with `as: show` in the list YAML (step 4) |
| A screen that is not one resource | A custom page (`noerd:make-custom-page`, see `noerd-module-development`) |

## 2. Generate the resource

Model and migration must exist. Then:

```bash
php artisan noerd:make-resource Thing --app={app}
```

It writes, into the module of the app (or the project):

- `src/Resources/ThingResource.php` (`app/Resources/` in the project; the class names the key `thing`) — `extends ModelResource`,
  `model()` — the model `Thing` names its YAMLs (`{app}::things-list`, `{app}::thing-detail`); `$listYaml` / `$detailYaml` only for other names
- `resources/js/pages/ThingsList.tsx` + `ThingDetail.tsx` (project: `resources/js/noerd/pages/{app}/`),
  named after the YAML (`{app}::things-list` → `{app}/ThingsList`)
- the route line in `routes/{app}-routes.php`, inside `['noerd']`, with the class imported
- `lists/things-list.yml`, `details/thing-detail.yml` (each with the mandatory `apps:` — who may use
  the screen on every channel: the app of the target; `access: admin` in the setup) and the navigation entry (both YAML copies)

```php
// routes/{app}-routes.php
use Noerd\{Module}\Resources\ThingResource;

// the list: index, bulk, reorder, type-dialog — the form: create, store, show, edit, update, destroy, changed
Route::noerd('{app}/things', ThingResource::class);
```

An existing file is overwritten only when you confirm it. The line registers the routes of the
list and the form of the resource under the standard names and URIs (`GET {app}/things` is
`{app}.things.index`, `GET {app}/things/{modelId}/edit` is `{app}.things.edit`) plus `.bulk`
(`{app}/things/bulk/{action}`), `.action` (`{app}/things/{modelId}/actions/{action}`) and its dialogs (`.dialog`, `.type-dialog`); the record parameter
is always a numeric `{modelId}`. `->middleware()`, `->where*()` and `->name('…')` (another name base)
reach every route of the line; `->except([...])` / `->only([...])` leave routes out (a list whose
rows open nothing: `->except(['create', 'store', 'show', 'edit', 'update', 'destroy', 'changed'])`).

## 3. The page — `resources/js/pages/{Entities}List.tsx`

```tsx
import NoerdList from '@noerd/react/components/list/NoerdList'
import type { ListData } from '@noerd/react/components/list/types'

export default function ThingsList({ list }: { list: ListData }) {
    return (
        <NoerdList
            list={list}
            // toolbar={…}                                     next to the search
            // cells={{ status: ({ row, cell }) => … }}         a column drawn by the page
            // empty={…}                                       instead of "no entries"
            // footer={…}                                      a row below the list
        >
            {/* above the rows */}
        </NoerdList>
    )
}
```

The page is yours to change (a summary above the rows, a footer), but what the list shows stays
YAML and resource: never fetch rows, build URLs from route names or format values in the page. The row
menu, the header actions, the dropdown and column filters, the view switcher and the bulk actions
are drawn by `<NoerdList>` from the YAML — an own list page never builds a dropdown, a popover or a
filter control for them. A control of its own above the rows comes from
`@noerd/react/components/ui` (`ActionMenu`, `Popover`, `ChoiceControl`, `Button`, …;
`docs/ui-parts.md`), never from `@ui-sdk/*`. A
module's pages are registered once in `resources/js/noerd-module.ts`
(`api.pages.registerGlob(import.meta.glob('./pages/**/*.tsx'), { prefix: '{app}' })`). Run `npm run build`
(or keep `npm run dev` running) after a change below `resources/js/`.

## 4. The list YAML — `lists/{entities}-list.yml` in BOTH places

The module template `app-modules/{module}/app-configs/{app}/lists/` AND the installed copy
`app-configs/{app}/lists/`. Flat in `lists/`, block style only.

```yaml
title: Things
defaultSort:
  field: created_at          # a sortable field; direction defaults to desc
  direction: desc
actions:
  - label: New Thing
    route: '{app}.things.create'    # the form of a new record, above the list
searchableColumns:
  - name
  - category.name
filters:
  - label: Status
    field: status
    type: picklist
    options:
      - value: open
        label: Open
      - value: done
        label: Done
columns:
  - field: name
    label: Name
  - field: status
    label: Status
    type: badge
    options:
      - value: open
        label: Open
      - value: done
        label: Done
  - field: total
    label: Total
    type: currency
  - field: created_at
    label: Created
    type: date
  - field: action                         # the row menu
    actions:
      - label: Close
        action: close                     # an action class; it asks what its $confirm says
enableBulkDelete: true
```

What each key does — all generic, never re-implement it:
- `columns:` — `field` (a field of the resource, a related column `category.name` or
  `custom_attributes.key`), `label`, `type` (`text`, `number`, `currency`, `date`, `datetime`,
  `bool`, `boolCheck`, `badge` + `options`, `badgeWithText`, `coloredText`, `preview`), `width`,
  `align`. A column whose field the resource does not declare is NOT rendered (the resource is
  the whitelist); the type of a plain column comes from the table when omitted.
  Values are formatted by the server in the person's locale — never in the page.
- `actions:` — header buttons: `route:` with `in: modal` (above the list), `page` (navigates) or `tab`,
  `url:`, or a step of the resource (`action:`, `dialog:`, `lookup:` — a lookup that answers a file
  downloads it), with `arguments:` (`$name` reads the scope of the list), `icon`, `style: secondary`, `shortcut`.
  The first one takes the "new entry" shortcut.
- the `action` column — the row menu: `action: name` runs a record action, `dialog: name` opens
  its dialog, `route:` + `arguments:` (`$id` is the row's id) opens a page. `action:` names an action class of
  the resource (`src/Actions/`); a name no action answers is left out.
- `enableBulkDelete: true` — the built-in delete of the ticked rows, ONE line (default `false`; each
  row through the gateway, deletion blockers apply; label, icon and question come from the core).
  Never an entry of `bulkActions:` — `noerd:lint` reports it.
- `bulkActions:` — any other action on the ticked rows: an action class of the resource with
  `$bulk = true`, run on every ticked row (step 5).
  `style: danger|primary`; the question it asks first is the step's `$confirm` (a dialog —
  `dialog:` — opens its form with the ticked ids and asks when it is sent). A bulk action — `enableBulkDelete: true` included — turns on
  the checkboxes; there is no key of its own for it.
- `searchableColumns:` — what the search looks in, on every channel; without it every text
  column of the type. `disableSearch: true` removes the search field.
- `defaultSort:` — sorting only works on fields the resource marks sortable.
- `filters:` — dropdown filters (`type: picklist|years|resource|dateFrom|dateUntil`, `options`,
  `default`; searchable above ten options by itself). A filter narrows the rows only when its `field` is filterable on the resource
  (`filterable` of its `contract()`, or a `filters` entry there handled by the resource's
  `applyFilters()`).
- `channels:` — where the list (or a view, `{list}--{view}.yml`) exists: `screen`, `api`, `mcp`, `agent`. Mandatory:
  a file that names none exists nowhere; no channel follows from another (`mcp` is not `agent`). A
  header button, a row action, a bulk action or a lookup (`- lookup: name`) may narrow itself with
  `channels:` of its own. Without `screen` its page
  answers 404, the navigation and the view switcher leave it out.
- `openRecord:` — what a row click opens: `as: edit|show` (the form of its record or the record to
  read, the same detail YAML without inputs; default `noerd.lists.open_record.as`, `edit`) and
  `in: modal|page` (above the list or a page of its own; default `noerd.lists.open_record.in`,
  `modal`). A resource without the wanted route opens the other one. A row that leads elsewhere (a
  custom page, another resource's page) names that target instead — `route:` (+ `in:`) with
  `arguments:` read off the row, or `url: $field` —, `openRecord: false` opens nothing.
- `groupBy:` — a field, or `field`, `direction`, `heading` (the column the heading reads) and `sum` (the
  columns of its subtotals): the rows are sorted by the group first, on every channel; heading, count
  and subtotals of the WHOLE group stand above its first row (tables only, not `displayMode: grid`).
- `editable: true` on a column — the cell is edited in the list with the input of the form's field and
  saved alone; the detail YAML must write the field.
- `reorder: sort` — rows are moved by hand (pointer or arrow keys) and numbered in that field; offered
  while the list is sorted by it and not narrowed. The detail YAML must write the field.
- `summary:` — a row over every selected row: `label` + `sum:`, or a `ListLookup` as `lookup:`.
- `empty:` on a column (the text of an empty cell), `show: false` on a column
  (answered, not drawn), `showLineNumbers: true`, `description:`.
- Filters, sorting and view come back for the session; the core keeps no filters under a name.
- Alternate views: a sibling file `{entities}-list--{view}.yml` (a complete config); the title
  becomes a switcher, the choice travels as `?view=`.

The list state is its query string (`search`, `sort`, `direction`, `page`, `per_page`, `view`,
`filter[column]`, `cf[field]` column filters) — every list is a plain, shareable GET. Column filters
are offered by the gateway per field type; there is nothing to configure.

## 5. Behaviour beyond the YAML

First the resource class — it holds on every channel (screen, REST, MCP): a filter that is no plain
equality is `applyFilters()`, a search the columns cannot express `searchWord()` (one word; `applySearch()` only for a value with blanks, such as a phone), a computed column
a read-only field (`values()` / `currentValue()`), a step on the ticked rows an action class in
`src/Actions/` with `$bulk` (named by `bulkActions:` of the list YAML). Options that need PHP are a
picklist (`options:` with `picklist:`).

What only the screen changes for one request, or needs besides the list, is the resource class as well:

```php
final class ThingResource extends ModelResource
{
    // The resolved YAML before it renders: it can hide or relabel, never unlock a field.
    public function listLayout(array $config, array $query): array
    {
        return $config;
    }

    // Further props of the page, next to `list`.
    public function listProps(array $query): array
    {
        return ['openTotal' => app(ThingTotalsService::class)->open()];
    }

    // A filter that is no plain equality.
    public function applyFilters(Builder $query, array $filters): void
    {
        parent::applyFilters($query, Arr::except($filters, 'overdue'));

        if (! empty($filters['overdue'])) {
            $query->overdue();
        }
    }
}
```

- A step on a record or on the ticked rows is an action class (`src/Actions/`, `extends
  Noerd\Resources\Action`, `$bulk = true` for `bulkActions:`) — the list names it; it runs on the
  channels of the list that names it, through the gateway (tenant, screen access, permission).
- Where a row click leads is YAML (`openRecord:`, step 4): by default the form of
  the record above the list.
- Rows are arrays (the read shape) on every path — never load models for the list.

## 6. Scoped, embedded and picking lists

- **Narrowed to a parent:** `scopes:` of the list and detail YAML (`- customer_id`; `optional: true` lists
  everything without the parent) — each must be a filterable field. The list is narrowed
  by `?customer_id=…`, every link carries it on and a new record is stored with it. Header `actions:` read it as `arguments: customer_id: $customer_id`.
- **Inside a form:** a tab of the parent's detail YAML loads the list as an embedded page:

  ```yaml
  tabs:
    - number: 1
      label: Master Data
    - label: Addresses
      route: sales.addresses.index
      arguments:
        customer_id: $modelId
      requiresId: true
  ```

- **Picker:** a relation field (`RelationFieldDefinition::model(listRoute: '{app}.things.index', …)`)
  opens the list with `?select=1`; the list then has no checkboxes and answers the
  clicked row. Narrow a picker with a list filter of the resource (`applyFilters()`).

## 7. Navigation, translations

- Navigation entry in `app-configs/{app}/navigation.yml` (both copies): `route: {app}.things.index`,
  `icon:`, `newRoute: {app}.things.create` for the "+".
- Labels are English; the translations go into the module's `resources/lang/{de,es,fr}.json`.

## 8. Test over HTTP

```php
$this->get('/{app}/things?search=Ada')
    ->assertOk()
    ->assertInertia(fn(AssertableInertia $page) => $page
        ->component('{app}/ThingsList')
        ->has('list.rows', 1)
        ->where('list.rows.0.link.url', "/{app}/things/{$thing->id}/edit"));
```

Prove mechanics (tenant isolation, search, a filter of the resource, an action), never the shipped
YAML. See `noerd-testing`.

## Done when

- [ ] resource, route line and pages exist (generated, not hand-copied)
- [ ] list YAML in both locations, block style, only fields the resource declares
- [ ] custom behaviour lives in the resource class — nothing in the page
- [ ] menus, filters and actions come from the YAML; an own control of the page is a part of `@noerd/react/components/ui`
- [ ] navigation + `{de,es,fr}.json` updated, `npm run build` run
- [ ] Pest HTTP test added and green, `vendor/bin/pint --dirty --format agent` run
