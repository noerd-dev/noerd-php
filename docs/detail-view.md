# Detail View

A detail view is the form of one record. You describe it in a YAML file: its title, its fields, and whatever stands
around them, such as tabs, buttons and the numbers of related records. noerd draws the form, loads the record,
validates the input and saves it.

The form belongs to a [resource](resources.md), the class that stands for one type of record. The same YAML also
decides what a [REST](rest-api.md) or [MCP](mcp.md) client may read and write, so a rule you write here holds there
too.

![A form with tabs, buttons and relation tiles](https://noerd.dev/assets/detail.png)

## A Complete Form

This is all a form needs:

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
    type: text
    span: 6
    required: true
  - field: email
    label: Email
    type: email
    span: 6
  - field: phone
    label: Phone
    type: phone
    span: 6
  - field: customer_since
    label: Customer Since
    type: date
    default: today
    span: 6
```

`apps:` says who may use the form and `channels:` where it exists; both are explained in
[Access & Channels](access.md). Labels and titles are translation keys: write them in English and
[translate them](languages.md).

The file is found by the name of the model: `Customer` uses `customer-detail.yml`, `InvoiceItem` uses
`invoice-item-detail.yml`. The route line of the resource makes it a page:

```php
// routes/web.php
use App\Resources\CustomerResource;
use Illuminate\Support\Facades\Route;

Route::middleware('noerd')->group(function (): void {
    Route::noerd('sales/customers', CustomerResource::class);
});
```

The form of a new customer now opens at `/sales/customers/create`, a stored one at `/sales/customers/5/edit`. The list
opens both above itself, in a [modal](modal.md). `php artisan noerd:make-resource Customer --app=sales` writes the
resource, the list, the form and the route line for you. [Pages & Routes](pages.md) lists every route.

The sections below add to this file, one feature at a time. [Detail Properties](#detail-properties) at the end lists
every key.

## Fields and the Grid

A form is a grid of twelve columns. `span:` says how many of them a field takes, and fields flow from left to right
into the next row. A field without `span:` takes three.

Group fields that belong together with a `block`, and leave a gap with a `spacer`:

```yaml
fields:
  - field: name
    label: Name
    span: 6
  - type: spacer
    span: 6
  - type: block
    title: Address
    fields:
      - field: street
        label: Street
        span: 8
      - field: city
        label: City
        span: 4
```

`field:` names a column of the table, a key of `custom_attributes` (`custom_attributes.region`), or a column of a
related record (`billingAddress.city`, see [Relation Forms](relation-forms.md)). `php artisan noerd:lint` reports a
field the resource does not have.

[Field Types](field-types.md) describes every type and the options all fields share: `required`, `readOnly`,
`default`, `showIf` and more.

## Tabs

Split a long form into panels: number the tabs and give each field the number of its tab. Fields without `tab:` stand
on the first panel.

```yaml
tabs:
  - number: 1
    label: General
  - number: 2
    label: Terms
fields:
  - field: name
    label: Name
    span: 6
  - field: status
    label: Status
    type: select
    span: 6
    tab: 2
    options:
      - value: active
        label: Active
      - value: blocked
        label: Blocked
```

All panels belong to one form and are saved together. When a save is refused, the form opens the first tab with an
error, and every tab holding one carries a red dot.

### Embedded Lists

A tab with `route:` shows another page inside the form, usually the list of the records that belong to this one:

```yaml
tabs:
  - number: 1
    label: General
  - label: Invoices
    route: sales.invoices.index
    arguments:
      customer_id: $modelId
    requiresId: true
    count:
      resource: invoice
      filters:
        customer_id: $modelId
```

`$modelId` is the id of the customer, and `$record.{field}` is a value of the record. `requiresId: true` hides the tab
until the customer is saved, because a new one has no invoices to show. `count:` puts a number on the tab, see
[Relation Tiles](#relation-tiles).

The list must know the parameter it is narrowed by. Name it in the `scopes:` of the list, with `optional: true` if the
list also has a page of its own that shows all invoices:

```yaml
# app-configs/sales/lists/invoices-list.yml
scopes:
  - field: customer_id
    optional: true
columns:
  - field: number
    label: Number
  - field: total
    label: Total
    type: currency
```

A record opened from the embedded list opens above the form, and saving it refreshes the list.

### Tab Properties

| Key | Description |
|---|---|
| `label` | The text of the tab. Required |
| `number` | Makes the tab a panel: it shows the fields with this `tab:` |
| `route` | Embeds the page of this route. A tab whose route does not exist, such as the page of a module that is not installed, is left out |
| `in` | `page` makes the tab a plain link to the route instead of embedding it |
| `arguments` | The parameters of the route |
| `requiresId` | `true` shows the tab for a saved record only |
| `count` | A number on the tab of a saved record |
| `showIf`, `showIfNot` | Shows or hides the tab by the values of the form, see [Conditional Display](field-types.md#conditional-display) |

### The Tab Bar in the Browser

The left and right arrow keys move between the tabs, Home and End jump to the first and the last. In a form with an
embedded page, Enter or Space opens the tab you moved to, so that you do not load every page on the way. In any other
form the tab opens at once. In a form that can be saved, the Tab key skips the tab bar and leads through the fields.

## Buttons

`actions:` puts buttons above the form. A button opens a page, follows an address, or runs a step of the resource:

```yaml
actions:
  - label: New Invoice
    icon: plus
    route: sales.invoices.create
    arguments:
      customer_id: $modelId
  - label: Block Customer
    action: block_customer
    showIfNot:
      field: status
      value: blocked
  - label: Send Statement
    dialog: send_statement
  - label: Print Statement
    lookup: print_statement
  - label: Website
    url: $record.website
    in: tab
```

An `action:` runs at once, a `dialog:` asks for input first, and a `lookup:` answers a file, which opens in a new
browser tab. All three are classes you write, see [Actions, Dialogs & Lookups](actions.md). When a step is done, the
form reads the record again.

A button stands on the form of a saved record only, unless you write `requiresId: false`. A step always needs a saved
record.

You rarely have to repeat a rule here. A step the person may not run gets no button. One that cannot run right now, for
example because the invoice is already paid, is shown disabled with the reason its class gives.

| Key | Description |
|---|---|
| `label` | The text of the button. Required |
| `icon` | A [Lucide](https://lucide.dev) icon before the text |
| `route` | The page to open. A button whose route does not exist is left out |
| `url` | An address instead of a route, or `$record.{field}` for one the record holds. The button is left out while that field is empty |
| `action`, `dialog`, `lookup` | The step to run |
| `arguments` | The parameters of the route or the lookup |
| `in` | Where it opens: `modal` (above the form, the default of a `route`), `page` (the default of a `url`) or `tab` (a new browser tab) |
| `confirm` | A question asked before a link is followed. A step asks its own |
| `requiresId` | `false` also shows a link on the form of a new record |
| `channels` | Offers the step on fewer channels than the form, see [One step on fewer channels](access.md#one-step-on-fewer-channels) |
| `showIf`, `showIfNot` | Shows or hides the button by the values of the form |

## Relation Tiles

A tile shows how many related records there are and opens their list above the form:

```yaml
relations:
  - label: Invoices
    icon: receipt
    route: sales.invoices.index
    arguments:
      customer_id: $modelId
    relation: invoices
```

`relation:` names the Eloquent relation to count. The method must declare its return type:

```php
public function invoices(): HasMany
{
    return $this->hasMany(Invoice::class);
}
```

Tiles stand above the form of a saved record. When the list is closed again, the numbers are up to date. A tile is left
out when its route does not exist or the person may not open the page.

### Counting Something Else

Sometimes the number is not a plain relation. `count:` then says where it comes from, either from the records of a
resource, narrowed by the filters of its list:

```yaml
relations:
  - label: Open Invoices
    icon: receipt
    route: sales.invoices.index
    arguments:
      customer_id: $modelId
    count:
      resource: invoice
      filters:
        customer_id: $modelId
        status: open
```

or from a [lookup](actions.md#lookups), a class of your own that answers the number:

```yaml
relations:
  - label: Overdue Days
    icon: calendar-clock
    route: sales.invoices.index
    arguments:
      customer_id: $modelId
    count:
      lookup: overdue_days
      arguments:
        year: 2026
```

The records are counted with the permissions of the person. A tab, a [navigation entry](navigation.md) and a
[dashboard card](dashboards.md) take the same `count:`.

| Key | Description |
|---|---|
| `label` | The text of the tile. Required |
| `route` | The page the tile opens. Required |
| `arguments` | The parameters of the route |
| `icon` | A Lucide icon |
| `relation` | The Eloquent relation to count, or a public method without parameters that is declared to return a query builder |
| `count` | Counts something else. Without `relation` and `count` the tile shows no number |
| `key` | A name for the tile. A module needs it for a tile it adds to the form of another module |
| `channels` | Offers the tile on fewer channels than the form |
| `showIf`, `showIfNot` | Shows or hides the tile by the values of the form |

## Saving

The buttons Delete and Save stand below the form. Ctrl+Enter, Ctrl+S (Cmd+S on a Mac) and Enter in a one-line input
save too. Ctrl+Enter can be changed, see [Keyboard Shortcuts](keyboard-shortcuts.md).

Only the fields of the YAML that are not `readOnly` are saved. The input is [validated](field-types.md#validation) on
the server, and each message appears under its field. After saving a new record you stay on its form. To do more than
save the fields, [override the write in the resource](resources.md#writing-records).

Two keys change what the save button says and asks:

```yaml
saveLabel: Send
saveConfirm: The invoice is sent to the customer. Continue?
```

The label may also follow the record. The first entry whose condition holds wins, and the one without a condition is the
fallback:

```yaml
saveLabel:
  - label: Save
    showIf: is_published
  - label: Publish
fields:
  - field: name
    label: Name
  - field: is_published
    type: checkbox
    readOnly: true
    show: false
```

`show: false` loads a field without drawing it, so the condition can read it.

### When Two People Edit the Same Record

If somebody else saved the record after you opened it, your save is refused with the reason, and your input stays. "Save
anyway" asks once more and then saves only the fields you changed. In those your values win, all others keep what the
other person saved.

### Deleting

The delete button asks "Are you sure you want to delete this entry?". Change the button and the question with
`deleteLabel` and `deleteMessage`:

```yaml
deleteLabel: Delete Customer
deleteMessage: The customer and their contacts are deleted. Continue?
```

A record that must stay says why in the `deletionBlocker()` of its model. The form then has no delete button, and every
other channel refuses the delete too. See [Preventing Deletion](resources.md#preventing-deletion).

## Read-Only Forms

`readOnly: true` on a field locks that field. On the form it locks the whole record:

```yaml
title: Payment
readOnly: true
```

Nobody can change or delete such a record, on any channel. If only some records are locked, decide it in PHP, see
[Rules That Depend on the Data](#rules-that-depend-on-the-data).

You do not need this key for [permissions](permissions.md). Somebody who may read a record but not change it gets the
form with locked fields and without a save button.

## The Record to Read

Every record also has a page without any inputs, at `/sales/customers/5` (the route `sales.customers.show`). It uses the
same YAML and draws each value as text: the label of an option, an amount with its currency, a date in the notation of
the reader. Tabs and tiles are there as well, but only the buttons that open something, such as a page or a file.

A list opens the form by default. Let it open this page instead with `openRecord:` in its YAML:

```yaml
# app-configs/sales/lists/customers-list.yml
openRecord:
  as: show
```

See [Opening records](list-view.md#opening-records).

## Quick Create

A long form is tedious when you only want to note a new customer. With `quickCreate: true` a new record starts with a
short form in a narrow window:

```yaml
quickCreate: true
fields:
  - field: name
    label: Name
    required: true
  - field: phone
    label: Phone
    type: phone
    quickCreate: true
  - field: customer_since
    label: Customer Since
    type: date
```

It shows the required fields and those marked `quickCreate: true`, one below the other, without tabs and buttons. Here
these are the name and the phone number. Saving leads to the full form.

## Filling In While Editing

A form can fill in fields while somebody is still editing, for example the due date as soon as the customer of an
invoice is chosen. You write the rule as a [reaction](resources.md#reactions) of the resource. When the field changes,
the form sends its current values to the server and puts the answer into the other fields. Nothing is saved until the
person saves the form.

What a new record starts with is a `default:` in the YAML, or [`defaults()`](resources.md#start-values) of the resource
when it depends on data.

## Rules That Depend on the Data

The YAML is the same for every record. If a paid invoice should be locked, or a field should offer different options per
customer, change the layout in the resource: [`detailLayout()`](resources.md#rules-that-depend-on-data) gets the parsed
YAML and returns it with your changes. They hold on every channel.

`screenLayout()` does the same for the screen alone. Use it for a hint, or to point out a value the person did not enter
themselves. `highlight: true` tints such a field in amber:

```php
// app/Resources/InvoiceResource.php
use Noerd\Helpers\LayoutFields;

public function screenLayout(array $layout, array $query, ?string $modelId): array
{
    $proposed = $modelId === null ? [] : $this->proposalService->fieldsOf((int) $modelId);

    $layout['fields'] = LayoutFields::map($layout['fields'] ?? [], fn (array $field): array => in_array($field['field'] ?? null, $proposed, true)
        ? [...$field, 'highlight' => true]
        : $field);

    return $layout;
}
```

## Scoped Forms

Some records only exist below another one, like the contacts of a customer. Name the parent in `scopes:` of both the
list and the form:

```yaml
# app-configs/sales/details/contact-detail.yml
title: Contact
scopes:
  - customer_id
fields:
  - field: name
    label: Name
    required: true
```

A contact created from the list of customer 5 is stored with `customer_id` 5. The parent is not a field of the form, and
the links between list and form carry it along. See
[Pages tied to a parent record](pages.md#pages-tied-to-a-parent-record).

## Position Tables

An invoice has positions: rows of a table inside the form. The table itself is a
[field type of your own](custom-fields.md#custom-field-types), because every kind of position calculates differently.
Its columns, however, can stand in the YAML, so that an installation can add, rename and reorder them:

```yaml
# app-configs/sales/details/invoice-detail.yml
positions:
  columns:
    - field: quantity
    - field: unit
      label: Unit
      type: select
      width: sm
      options:
        picklist: units
    - field: name
      label: Name
      width: auto
    - field: delivery_date
      label: Delivery Date
      type: date
      width: lg
fields:
  - field: number
    label: Number
  - field: positions
    type: invoicePositions
    span: 12
```

| Key | Description |
|---|---|
| `field` | A column in the table of the positions. Required |
| `label` | The heading |
| `type` | `text` (default), `number`, `date`, `checkbox` or `select` |
| `width` | `xs`, `sm`, `md` (default), `lg`, `xl`, or `auto` for the space that is left |
| `options` | The choices of a `select`: rows of `value` and `label`, or a [picklist](custom-fields.md#picklists) |
| `placeholder` | The text of an empty cell |
| `step` | The step of a `number` |
| `readOnly` | Shown, but not editable |

A class of yours says which columns must always be there and which may never be shown:

```php
use Noerd\Contracts\DefinesPositionColumns;
use Noerd\Data\Positions\PositionColumn;

class InvoicePositionColumns implements DefinesPositionColumns
{
    public function columns(string $modelClass): array
    {
        return [
            PositionColumn::make('quantity')->label('Quantity')->number(),
            PositionColumn::make('total')->label('Total')->number()->readOnly(),
        ];
    }

    public function forbidden(): array
    {
        return ['invoice_id'];
    }
}
```

The YAML may rename, resize and move the columns of `columns()`. If it leaves one out, it is put back. Merge both in
`detailLayout()` and hand the result to your field:

```php
use Noerd\Services\Positions\PositionColumnResolverService;

$columns = app(PositionColumnResolverService::class)->resolve(new InvoicePositionColumns(), InvoicePosition::class, $layout);

$layout['fields'] = LayoutFields::map(
    $layout['fields'] ?? [],
    fn (array $field): array => ($field['field'] ?? null) === 'positions'
        ? [...$field, 'columns' => array_map(fn (PositionColumn $column): array => $column->toArray(), $columns)]
        : $field,
);
```

The React element finds them in `props.field.columns` and turns a `width` into a class with `positionWidthClass()` from
`@noerd/react/components/detail/position-widths`.

Also register the table in the `boot()` method of a service provider. A permissions module with a layout editor can then
offer its columns:

```php
use Noerd\Services\PositionTableRegistryService;

app(PositionTableRegistryService::class)->register('invoice-detail', InvoicePositionColumns::class, InvoicePosition::class);
```

## Adjusting the Page

Most forms need no React at all. If yours should show something the YAML cannot, change its page. It lies in
`resources/js/noerd/pages/sales/CustomerDetail.tsx`, in a module in `resources/js/pages/CustomerDetail.tsx`, and renders
`<NoerdDetail>`:

```tsx
import NoerdDetail from '@noerd/react/components/detail/NoerdDetail'
import type { DetailData } from '@noerd/react/components/detail/types'

export default function CustomerDetail({ detail }: { detail: DetailData }) {
    return (
        <NoerdDetail
            detail={detail}
            panels={{
                2: ({ form }) => <p className="text-sm text-gray-500">City: {form.get<string>('city')}</p>,
            }}
        />
    )
}
```

This adds a line below the fields of the second tab and leaves everything else to the YAML. If there is no such file,
for example because you deleted it, noerd draws the form with a general page.

| Prop | What it does |
|---|---|
| `detail` | The form, as the page received it. Required |
| `header` | Replaces the title row |
| `actions` | Stands below the buttons, above the tabs |
| `panels` | Adds something below the fields of a tab, by the number of the tab. Each entry is a function |
| `children` | Stands below the tabs |
| `footer` | Replaces the Delete and Save buttons |

Each of them except `detail` can be a function that gets `{ form, detail, page }`. `header`, `actions`, `children` and
`footer` also take plain JSX. Further props of the page come from `detailProps()` of the resource. With `form` you work
on the record:

| Member | Description |
|---|---|
| `form.get(path)`, `form.set(path, value)` | Reads and writes a value: `form.get('name')` |
| `form.values` | All values |
| `form.dirty()` | Whether there is unsaved input |
| `form.save()`, `form.destroy()` | Saves or deletes the record. Both answer a promise of whether it worked |
| `form.errors` | The validation messages by field |
| `form.processing` | Whether a request is running |
| `form.failed` | Whether the validation refused the last save |
| `form.refusal` | Why the server refused a save or a delete, otherwise `null` |

Inside a component of your own below `<NoerdDetail>` you get the same object from `useRecordForm()` of
`@noerd/react/hooks`.

> **Note:** Only fields of the YAML are saved. If your page writes another value with `form.set()`, add the field to the
> YAML with `show: false`.

## Fields and Buttons of Other Modules

A form shows what its YAML names, nothing is added behind your back. A module that extends the form of another module
writes its fields, tabs, buttons and tiles into the YAML of your project when it is installed or updated. You see them
in the file and can move them. To get rid of one, comment it out: the next update leaves it that way.
[Install & Update Commands](module-commands.md) shows how a module does this.

## Testing

A form is tested over HTTP, like any other page. See [Testing](testing.md).

## Detail Properties

Every key of a detail YAML:

| Key | Description |
|---|---|
| `title` | The title of the form |
| `description` | A text below the title |
| `about` | One sentence on what the records are, for clients without a screen such as an MCP assistant |
| `apps` | The tenant apps whose people may use the form, see [Who may use a screen](access.md#who-may-use-a-screen) |
| `access` | `members` (everybody in the tenant) or `admin`. A form needs `apps`, `access` or both |
| `channels` | Where the form exists: `screen`, `api`, `mcp`, `agent`. Required, see [Where a screen exists](access.md#where-a-screen-exists) |
| `fields` | The fields, see [Field Types](field-types.md) |
| `cols` | The number of grid columns, `12` by default |
| `tabs` | The tab bar, see [Tabs](#tabs) |
| `actions` | The buttons above the form, see [Buttons](#buttons) |
| `relations` | The tiles above the form, see [Relation Tiles](#relation-tiles) |
| `lookups` | [Lookups](actions.md#lookups) that only clients without a screen need. Each entry is a name, or `lookup` with `channels` |
| `positions` | The columns of a position table, see [Position Tables](#position-tables) |
| `scopes` | The parent the record belongs to, see [Scoped Forms](#scoped-forms) |
| `quickCreate` | `true` starts a new record with a short form, see [Quick Create](#quick-create) |
| `readOnly` | `true` locks the record on every channel, see [Read-Only Forms](#read-only-forms) |
| `saveLabel` | The text of the save button, or a list of texts with conditions |
| `saveConfirm` | A question asked before saving |
| `deleteLabel` | The text of the delete button |
| `deleteMessage` | The question asked before deleting |
| `modalPosition` | Where the form stands when it is open as a modal: `center` (default) or `right`, a panel at the right edge |
| `poll` | Reads the record again every so many seconds, at least `5`. It pauses while the browser tab is hidden or the form has unsaved input |

The look of all forms is set once for the installation, see [Themes](themes.md).
