# List View

A list shows the records of a [resource](resources.md) as a table, with a search, sorting, filters, pages, a menu per row
and steps for the ticked rows. You describe it in a YAML file, and noerd draws it.

![A list of customers with a search field, filters and a button for a new customer](https://noerd.dev/assets/list.png)

The generator writes the file together with the resource, the form and the route:

```bash
php artisan noerd:make-resource Customer --app=sales
```

## A Complete List

```yaml
# app-configs/sales/lists/customers-list.yml
title: Customers
description: Everybody who bought from us
apps:
  - SALES
channels:
  - screen
  - mcp
defaultSort:
  field: name
  direction: asc
searchableColumns:
  - name
  - email
  - city
actions:
  - label: New Customer
    route: sales.customers.create
enableBulkDelete: true
columns:
  - field: name
    label: Name
    width: 12
  - field: city
    label: City
    width: 8
  - field: status
    label: Status
    width: 6
    type: badge
    options:
      - value: active
        label: Active
        color: green
      - value: archived
        label: Archived
  - field: revenue
    label: Revenue
    width: 6
    type: currency
  - field: customer_since
    label: Customer Since
    width: 6
  - field: action
    actions:
      - label: Invoices
        route: sales.invoices.index
        arguments:
          customer_id: $modelId
```

The list has its own address, `/sales/customers`, and the route name `sales.customers.index`. Both come from
[the route line of the resource](pages.md). A click on a row opens the form of the customer above the list.

`apps:` says who may use the list, and `channels:` whether it also exists for the REST API, for assistants and for agents.
Both are explained in [Access](access.md). Texts such as `title` and `label` are translation keys.

The resource finds the file by the name of its model: `Customer` belongs to `customers-list.yml`. If your file has another
name, set `$listYaml` in the [resource class](resources.md#how-a-resource-finds-its-screens).

## Columns

Each entry of `columns:` shows one [field](resources.md#fields) of the resource. That is a column of the table, a
[computed value](resources.md#computed-values), a key of `custom_attributes` or a column of a
[related record](resources.md#related-records):

```yaml
# app-configs/sales/lists/invoices-list.yml
columns:
  - field: number
    label: Number
    width: 2
  - field: customer.name
    label: Customer
    width: 3
  - field: custom_attributes.cost_center
    label: Cost Center
    empty: None
  - field: created_at
    show: false
```

- `width` is a share, not a number of pixels. A column with `3` is three times as wide as one with `1`.
- `empty` is the text of a cell without a value. Zero counts as no value here.
- `show: false` draws no column. A client of the REST API or MCP still gets the value.
- A column whose field the resource does not know is left out, and `noerd:lint` reports it.

### Column Types

Without a `type`, noerd takes it from the database column: a `date` column becomes a date, a `tinyint(1)` a yes/no icon. Name
the type where the database cannot know it:

| Type | What the cell shows |
|---|---|
| `text`, `email`, `tel`, `url` | The value as text |
| `number`, `currency` | A number or an amount in the notation of the reader, aligned to the right |
| `date`, `datetime`, `time` | A date or time in the notation of the reader |
| `bool` | An icon for yes or no |
| `boolCheck` | A check mark for yes, nothing for no |
| `badge` | The label of the matching entry of `options:` as a badge |
| `relationLink` | A link to another record, see below |
| `relationBadge` | The title of the record a foreign key points at |
| `richText` | The first 120 characters of a formatted text |
| `customAttribute` | The value of a custom attribute in readable form |
| `badgeWithText` | A badge next to a text |
| `coloredText` | A text with a color of its own, a prefix or an icon |
| `preview` | A picture or an icon |

A badge gets its color from `color:` in its option: `green`, `yellow`, `orange`, `red`, `blue`, `purple` or `gray`, and
is gray without one. The values below take the same names.

The last three types need more than a plain value. A [computed value](resources.md#computed-values) answers an array for
them:

| Type | The value |
|---|---|
| `badgeWithText` | `badge`, `text` and `variant`: `neutral`, `primary`, `success`, `warning` or `danger` |
| `coloredText` | `text`, `color`, `prefix` and `icon` |
| `preview` | The address of the picture, or `icon`, `color` and `label` |

### Links in a Cell

A `relationLink` turns a cell into a link to another record:

```yaml
# app-configs/sales/lists/invoices-list.yml
columns:
  - field: number
    label: Number
  - field: customer.name
    label: Customer
    type: relationLink
    route: sales.customers.edit
    arguments:
      modelId: $customer_id
```

An argument with a `$` reads a value of the row. If the invoice has no customer, the cell shows plain text.

### Your Own Cells

For a special cell in a single list, [adjust its page](#adjusting-the-page). If several lists need it, a
[module](creating-modules.md) registers it once. Give it a name in the service provider:

```php
use Noerd\Services\ListCellRendererRegistryService;

app(ListCellRendererRegistryService::class)->register('signedAmount', 'sales::signed-amount');
```

Then register the folder with the component in `noerd-module.ts`:

```ts
api.cells.registerGlob(import.meta.glob('./cells/**/*.tsx'), { prefix: 'sales' })
```

The component `cells/signed-amount.tsx` gets the `value`, the formatted `text`, the `row` and the `column`. A list uses it
with `cell: signedAmount` next to the `type`.

## Opening Records

A click on a row, or Enter on the highlighted one, opens the form of the record above the list. Change that with
`openRecord:`:

```yaml
openRecord:
  as: show
  in: page
```

| Key | Value | What opens |
|---|---|---|
| `as` | `edit` (default) | The form |
| | `show` | [The record to read](detail-view.md#the-record-to-read), without inputs |
| `in` | `modal` (default) | A [modal](modal.md) above the list |
| | `page` | A page of its own |

The defaults for all lists are `noerd.lists.open_record.as` and `noerd.lists.open_record.in` in `config/noerd.php`. A list that
is itself shown in a modal or in the tab of a form always opens its records above itself, so nobody loses the page around it.
With `in: page`, the header buttons leave the list as well, unless they name an `in:` of their own.

A row can also lead to a different page, such as a [custom page](custom-pages.md) or the record of another resource:

```yaml
openRecord:
  route: sales.customers.file
  arguments:
    modelId: $id
```

`$id` is the id of the row, and any other name reads that field of the row. A row whose argument is empty opens nothing. If a
field of the row already holds the address, write `url: $open_url`. With `openRecord: false`, a click does nothing.

## Header Buttons

The entries of `actions:` become buttons above the list:

```yaml
actions:
  - label: New Customer
    route: sales.customers.create
  - label: Import
    dialog: import_customers
    style: secondary
    icon: upload
  - label: Price List
    route: sales.price-list
    in: page
    style: secondary
```

`route:` opens a page above the list. With `in: page` it takes the place of the list, and with `in: tab` it opens in a new
browser tab. `action:` runs an [action](actions.md) at once, `dialog:` opens the form of a [dialog](actions.md), and `lookup:`
opens the file a [lookup](actions.md#lookups) answers, such as a PDF. All three have to be steps that need no record.

`style: secondary` makes a button less prominent. The first button answers the key `n`, and `shortcut:` gives another
button a key of its own, see [Keyboard Shortcuts](keyboard-shortcuts.md).

You do not have to hide buttons yourself. People only see the ones they may use, and a button whose route does not exist is
left out.

## Row Menu

A column with `field: action` gets a menu in every row:

```yaml
columns:
  - field: name
    label: Name
  - field: action
    actions:
      - label: Invoices
        route: sales.invoices.index
        arguments:
          customer_id: $modelId
      - label: Archive
        action: archive_customer
        icon: archive
      - label: Print
        lookup: print_customer
```

The entries work like the header buttons, but on the record of their row. `$modelId` is the id of the row, and any
other `$name` reads a field of it. If an action asks a question first, the question stands in [its class](actions.md), not
here. After the action the list reads its rows again and shows the message of the action.

## Bulk Actions

As soon as a list has a bulk action, every row gets a checkbox. The buttons appear below the list once something is ticked.
Deleting is built in and needs a single line. Everything else goes into `bulkActions:`:

```yaml
enableBulkDelete: true
bulkActions:
  - label: Archive
    action: archive_customer
  - label: Assign
    dialog: assign_customers
  - label: Compare
    route: sales.customers.compare
```

An action runs once for every ticked record. A dialog opens once, and what the person enters applies to all of them. A
`route:` opens a page of yours above the list, which finds the ids in the query parameter `ids`.

The class of an action or dialog needs `protected bool $bulk = true;`, see [Actions](actions.md). `style: danger` or `primary`
changes the look of a button. An entry with `route:` can ask a question first with `confirm:`.

If one record is refused, for example because it still has invoices, the others are processed anyway. The message says how
many were done and why the rest was not. Up to 500 records are possible at once, and only rows on the current page stay ticked.

## Summary Row

A row with totals below the list counts every record the search and the filters select, not only the current page:

```yaml
# app-configs/sales/lists/invoices-list.yml
summary:
  label: Total
  sum:
    - total
columns:
  - field: number
    label: Number
  - field: total
    label: Total
    type: currency
```

If adding up a column is not enough, calculate the row in a lookup that extends `ListLookup`. It gets the query of the list,
already narrowed, and answers a value for each column it wants to fill:

```php
namespace App\Lookups;

use App\Resources\InvoiceResource;
use Illuminate\Database\Eloquent\Builder;
use Noerd\Resources\ListLookup;

final class OpenInvoiceTotal extends ListLookup
{
    protected string $resource = InvoiceResource::class;

    public function description(): string
    {
        return 'The unpaid amount of the invoices in the list.';
    }

    public function handle(Builder $rows): array
    {
        return [
            'number' => __('Unpaid'),
            'total' => (float) $rows->where('status', '!=', 'paid')->sum('total'),
        ];
    }
}
```

```yaml
summary:
  lookup: open_invoice_total
```

## Groups

`groupBy:` puts a heading above the rows that belong together, with their number and subtotals:

```yaml
# app-configs/sales/lists/invoices-list.yml
groupBy:
  field: customer_id
  heading: customer.name
  sum:
    - total
columns:
  - field: number
    label: Number
  - field: customer_id
    show: false
  - field: customer.name
    show: false
  - field: total
    label: Total
    type: currency
```

`heading` names the column the heading shows. Without it, the heading is the value of `field` itself, and `groupBy: status` is
enough. Every field you name here has to be a column of the list, with `show: false` if it should not appear twice.

The rows are sorted by the group first and by the chosen column within it. `direction: desc` turns the order of the groups
around. The number and the subtotals cover the whole group, even if it continues on the next page.

## Multiple List Views

A list can have several views, for example one for each way of working with it. Each view is a file of its own next to the
list, named with two hyphens:

```yaml
# app-configs/sales/lists/customers-list--top.yml
title: Top Customers
channels:
  - screen
defaultSort:
  field: revenue
  direction: desc
columns:
  - field: name
    label: Name
  - field: revenue
    label: Revenue
    type: currency
```

The title of the list becomes a menu that switches between them, and the address gets `?view=top`. A view is a complete list
with its own columns, filters and buttons. Only `apps:` and `access:` come from the main list. A view exists on the channels
it names, so one with nothing but `mcp` is a [list for assistants alone](access.md#a-file-for-one-channel-only).

## Cards

With `displayMode: grid`, the records appear as cards instead of rows:

```yaml
# app-configs/sales/lists/products-list--cards.yml
title: Product Cards
channels:
  - screen
displayMode: grid
gridColumns: 3
columns:
  - field: picture
    type: preview
  - field: name
    label: Name
  - field: price
    label: Price
    type: currency
```

The first `preview` column is the picture, the next one with a value the title, and the rest follows as lines. `gridColumns`
sets the number of cards per row on a wide screen, from 1 to 6, with 4 as the default. Smaller screens show fewer.

Search, filters, the row menu and bulk actions work as in a table. Yes/no columns, group headings, line numbers, editable
cells and the summary row do not appear on cards.

## Editing Cells in the List

Let people change a value without opening the form:

```yaml
columns:
  - field: name
    label: Name
  - field: credit_limit
    label: Credit Limit
    type: currency
    editable: true
```

A click turns the cell into an input. Enter or leaving it saves the value, Escape takes it back. The value is saved like in
the form, with the same rules, and an error appears at the cell.

The form of the resource has to contain the field as well. This works for text, numbers, amounts, dates, checkboxes and
selects with written-out options. A person who may not change the record sees plain text.

## Sorting Rows by Hand

If the records have an order of their own, name the number that stores it:

```yaml
reorder: sort_order
columns:
  - field: name
    label: Name
```

Every row then gets a handle to drag it, or to move it with the arrow keys. The number has to be a field of the form, with
`show: false` if nobody should type it in.

The handle is there while the list is sorted by this number, which is the default of such a list, and while no search and no
filter is active. The list may have up to 1,000 records, and it cannot be grouped.

## Lists of One Parent Record

Often a list should show only the records that belong to another one, such as the invoices of one customer. Name the foreign
key in `scopes:`:

```yaml
# app-configs/sales/lists/invoices-list.yml
title: Invoices
scopes:
  - field: customer_id
    optional: true
actions:
  - label: New Invoice
    route: sales.invoices.create
    arguments:
      customer_id: $customer_id
columns:
  - field: number
    label: Number
```

`/sales/invoices?customer_id=5` now lists the invoices of customer 5, and `/sales/invoices` still lists all of them. Leave
`optional: true` out, as in the short form `- customer_id`, if the list makes no sense without a customer. It is empty then
until the address names one.

In a button of the header, `$customer_id` reads this value. The most common place for such a list is a tab in the form of the
customer, see [Embedded Lists](detail-view.md#embedded-lists).

## Refreshing Automatically

If the records change without the person doing anything, let the list read its rows again every few seconds:

```yaml
poll: 15
columns:
  - field: number
    label: Number
```

The shortest interval is 5 seconds. The list pauses while its browser tab is in the background.

## Adjusting the Page

A list needs no React. If a cell should show something the YAML cannot, change its page. In a project it is
`resources/js/noerd/pages/sales/CustomersList.tsx`:

```tsx
import NoerdList from '@noerd/react/components/list/NoerdList'
import type { ListData } from '@noerd/react/components/list/types'
import { __ } from '@noerd/react/runtime'

export default function CustomersList({ list }: { list: ListData }) {
    return (
        <NoerdList
            list={list}
            cells={{
                name: ({ cell }) => <strong>{cell.text}</strong>,
            }}
            empty={<p>{__('No customers yet.')}</p>}
        />
    )
}
```

| Prop | What it does |
|---|---|
| `list` | The list, as the page received it. Required |
| `cells` | Draws the cells of a field, by the name of the field. Each function gets `cell`, `row` and `column` |
| `empty` | Replaces the text of an empty list |
| `toolbar` | Stands at the end of the row with the search and the filters |
| `actions` | Stands before the buttons of the header |
| `children` | Stands above the rows |
| `footer` | Stands below the list. The bulk actions replace it while rows are ticked |

`cell.text` is the formatted text and `cell.value` the value behind it. `cells` and `empty` work in tables, not on cards. See
[Page Files](pages.md#the-pages) for where these files live.

## What the YAML Cannot Say

If something depends on data or needs a query of your own, it goes into the resource class:

- [Computed values](resources.md#computed-values) for columns no table column holds
- [Filters that need PHP](list-filters.md#filters-that-need-php) and [a search of its own](list-filters.md#a-search-of-its-own)
- `listLayout()` to [change the YAML for one request](resources.md#rules-that-depend-on-data), for example the title
- `listProps()` for [further props of the page](pages.md#more-data-for-a-page)

### Exporting the Records

noerd has no export of its own. If you write one, `ListRecordsService` gives you what the person sees in the list, with the
records of all pages:

```php
use Noerd\Services\ListRecordsService;

$service = app(ListRecordsService::class);
$export = $service->read('customer', $request->query());

foreach ($export->rows() as $row) {
    foreach ($export->columns as $column) {
        $text = $service->text(data_get($row, $column['field']), $column);
    }
}
```

`read()` takes the key of the resource and the query string of the list. It throws an `AuthorizationException` if the person
may not read the list. Add the button as a [header tool](shell.md).

## List Properties

All keys of a list YAML:

| Key | Description |
|---|---|
| `title` | The title of the page |
| `description` | A text above the rows |
| `about` | What the records are, for clients without a screen such as assistants |
| `apps`, `access` | Who may use the list, see [Access](access.md#who-may-use-a-screen) |
| `channels` | Where the list exists: `screen`, `api`, `mcp`, `agent`. Required |
| `columns` | The [columns](#columns) |
| `actions` | The [buttons above the list](#header-buttons) |
| `openRecord` | What a click on a row [opens](#opening-records) |
| `enableBulkDelete` | `true` lets people delete the ticked rows |
| `bulkActions` | Further [steps for the ticked rows](#bulk-actions) |
| `searchableColumns` | [What the search looks in](list-filters.md#search) |
| `disableSearch` | `true` hides the search field |
| `filters` | The [filters above the list](list-filters.md#header-filters) |
| `defaultSort` | `field` and `direction` of the [order](list-filters.md#sorting) the list starts with |
| `scopes` | The [parent record](#lists-of-one-parent-record) that narrows the list |
| `summary` | The [row with totals](#summary-row): `label` and `sum`, or `lookup` |
| `groupBy` | The [groups](#groups): `field`, `direction`, `heading`, `sum` |
| `displayMode` | `table` (default) or `grid` for [cards](#cards) |
| `gridColumns` | Cards per row, 1 to 6 |
| `reorder` | The field that stores [an order made by hand](#sorting-rows-by-hand) |
| `poll` | [Seconds between two refreshes](#refreshing-automatically), at least 5 |
| `showLineNumbers` | `true` numbers the rows |
| `lookups` | [Lookups](actions.md#lookups) for assistants and agents that no button shows |
| `modalPosition` | `right` opens the list [at the right edge](modal.md#position-and-size) when it is shown in a modal |

### Column Properties

| Key | Description |
|---|---|
| `field` | The field to show, or `action` for the [row menu](#row-menu) |
| `label` | The heading |
| `type` | The [column type](#column-types) |
| `width` | The share of the width, `1` by default |
| `align` | `left`, `center` or `right` |
| `empty` | The text of a cell without a value |
| `options` | The choices of a badge: rows with `value`, `label` and `color`, `picklist:` with a name, or `collection:` with the key of a setup collection. The column filter offers them too |
| `show` | `false` draws no column |
| `editable` | `true` lets people [edit the cell](#editing-cells-in-the-list) |
| `recordTitle` | `true` makes this column the name of the record in pickers and links. Otherwise it is the first text column |
| `translatable` | `true` for a text stored in several languages |
| `route`, `arguments`, `in` | The target of a [`relationLink`](#links-in-a-cell) |
| `cell` | A [cell of your own](#your-own-cells) |
| `actions` | The entries of the row menu, only for `field: action` |

### Button Properties

| Key | Header | Row menu | Bulk | Description |
|---|---|---|---|---|
| `label`, `icon` | yes | yes | yes | The text and a [Lucide icon](https://lucide.dev/icons) |
| `route`, `arguments` | yes | yes | yes | The page to open and its parameters |
| `in` | yes | yes | no | Where the page opens: `modal` (default), `page` or `tab` |
| `url` | yes | yes | no | An address instead of a route |
| `action`, `dialog` | yes | yes | yes | The step to run |
| `lookup` | yes | yes | no | The lookup whose file opens |
| `style` | yes | no | yes | `primary` or `secondary`, for bulk actions also `danger` |
| `shortcut` | yes | no | no | A key for the button |
| `confirm` | no | no | yes | The question before a `route:` opens |
| `channels` | yes | yes | yes | Offers the step on [fewer channels](access.md#one-step-on-fewer-channels) than the list |
