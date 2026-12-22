# Modals & Frames

A modal in noerd is an ordinary page shown above another one. A form, a list or a custom page needs no second version for it:
every page has an address, and the address can open in a modal.

![The form of an invoice opened as a modal above the list of invoices](https://noerd.dev/assets/modal.png)

Most of the time you do nothing at all. A click on a row of a list already opens the form above the list, and after saving,
the list shows the new values. This page explains how to open your own pages this way, and what to know when they save
something.

## Opening a Page from YAML

Every button, link and navigation entry names a route. `in:` says where its page opens:

```yaml
# app-configs/sales/details/customer-detail.yml
actions:
  - label: New Invoice
    route: sales.invoices.create
    arguments:
      customer_id: $modelId
  - label: Customer File
    route: sales.customers.file
    arguments:
      modelId: $modelId
    in: page
fields:
  - field: name
    label: Name
```

| `in` | Where the page opens |
|---|---|
| `modal` | Above the current page |
| `page` | In place of the current page |
| `tab` | In a new browser tab |

Without `in:`, a button, a row and a tile open a modal. A navigation entry and a card of a dashboard leave the page, and so
does everything that names a `url:` instead of a route.

`arguments:` fill the parameters of the route. What is no parameter goes into the query string, so the first button opens
`/sales/invoices/create?customer_id=5`. A value with a `$` is read from the page: `$modelId` is the id of the record.

If the route does not exist, for example because an optional module is not installed, the button is not shown.

## Opening a Page from React

In a page of your own, ask `useSurface()`. The surface is the place your page is shown in, whether that is the browser window,
a modal or a tab:

```tsx
import Button from '@noerd/react/components/ui/Button'
import { useSurface } from '@noerd/react/hooks'
import { __ } from '@noerd/react/runtime'

export default function NewInvoiceButton({ url }: { url: string }) {
    const surface = useSurface()

    return (
        <Button onClick={() => surface.follow({ url, modal: true }, { onClose: () => void surface.reload() })}>
            {__('New Invoice')}
        </Button>
    )
}
```

The first parameter of `follow()` is a link. It opens as a modal with `modal: true`, in a new browser tab with `newTab: true`,
and otherwise replaces the current page. With `null` nothing happens. The second parameter takes options:

| Option | What it does |
|---|---|
| `onClose` | Runs when the modal was closed, whether something was saved or not |
| `size` | `narrow` opens a small modal, for example for a short question |
| `onSelect`, `onSelectMany`, `selected` | Turn the page into a [picker](#picking-a-record) |

### Building the Link in PHP

The address comes from the server, as a prop of your page. Laravel's `route()` is enough if you know that the page exists. For a
page of an optional module, use `LinkResolver`. It answers `null` if there is no such page:

```php
use Noerd\Presenters\LinkResolver;

'invoiceLink' => LinkResolver::fromYaml([
    'route' => 'sales.invoices.edit',
    'arguments' => ['modelId' => $invoice->id],
]),
'invoicesUrl' => LinkResolver::url('sales.invoices.index', ['customer_id' => $customer->id]),
```

`fromYaml()` takes the keys you know from the YAML and returns a link you can hand to `follow()` as it is. `url()` returns only
the address.

To show a list or a form inside your page instead of above it, use
[`<EmbeddedPage>`](custom-pages.md#embedding-lists-and-forms).

## Picking a Record

Any list can hand a record back to the page that opened it. Add `select=1` to its address and pass `onSelect`:

```tsx
surface.follow(
    { url: `${customersUrl}?select=1`, modal: true },
    { onSelect: (customer) => assign(customer.id, String(customer.values.name)) },
)
```

A click on a row then calls `onSelect` and closes the modal instead of opening the record. `customer.id` is the id as a string,
`customer.values` holds the fields of the row, and `customer.title` its name.

For several records use `select=many`. The rows get checkboxes, and "Apply selection" hands over the ids:

```tsx
surface.follow(
    { url: `${customersUrl}?select=many`, modal: true },
    { selected: invited, onSelectMany: (ids) => setInvited(ids) },
)
```

`selected` names the records that are ticked from the start. The ticks stay while the person searches, filters or turns the
page.

In a form you need none of this. A [relation field](custom-fields.md) picks its record by itself, and a
[custom page](custom-pages.md#writing-records-from-the-page) has a shorter way with `pick()`.

A page of your own can be a picker too. It calls `surface.select?.({ id: '5', values: { name: 'Ada Lovelace' } })` when the
person has chosen.

## Closing and Refreshing

The surface also closes the modal your page is in and refreshes what is around it:

| Member | What it does |
|---|---|
| `surface.close(fallback)` | Closes the modal. A page in the browser window goes to the address `fallback` instead |
| `surface.reload()` | Reads the props of this page again. `{ only: ['invoices'] }` reads only some of them |
| `surface.changed()` | Makes all pages beneath read their data again. Call it after your page wrote something |
| `surface.visit(url)` | Shows another page in the same place |
| `surface.kind` | `page`, `modal`, or `embed` inside a tab |

`reload()` and `changed()` keep what somebody has typed into a form and not saved yet. For a reload the person did not ask for,
such as one every few seconds, pass `background: true`, so it does not get in the way of a click.

If your page holds input of its own, tell noerd about it. The person is then asked before the modal closes:

```tsx
import { useUnsaved } from '@noerd/react/hooks'

useUnsaved(note !== '')
```

## Saving in a Modal

Lists, forms, dialogs and the tools of a [custom page](custom-pages.md) already work in a modal. This section is only for pages
with a controller of your own.

In the page, `useSetupForm()` holds the input and sends it:

```tsx
import Button from '@noerd/react/components/ui/Button'
import InputError from '@noerd/react/components/ui/InputError'
import TextInput from '@noerd/react/components/ui/TextInput'
import PageLayout from '@noerd/react/components/page/PageLayout'
import { useSetupForm, useSurface } from '@noerd/react/hooks'
import { __ } from '@noerd/react/runtime'

export default function NewPriceList({ storeUrl }: { storeUrl: string }) {
    const form = useSetupForm({ name: '' }, useSurface())

    return (
        <PageLayout title={__('New Price List')}>
            <TextInput value={form.data.name} onChange={(value) => form.set('name', value)} />
            <InputError messages={form.errors.name} />
            {form.refusal && <p>{form.refusal}</p>}
            <Button loading={form.processing} onClick={() => void form.send('post', storeUrl)}>
                {__('Save')}
            </Button>
        </PageLayout>
    )
}
```

The controller validates as usual and answers with a `FrameAnswer`:

```php
use App\Models\PriceList;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Noerd\Http\FrameAnswer;

public function store(Request $request): JsonResponse|RedirectResponse
{
    PriceList::create($request->validate(['name' => ['required', 'string', 'max:255']]));

    return FrameAnswer::make(__('Price list created.'), close: true)->respond($request);
}
```

The message appears, the modal closes, and the pages beneath show the new data. If somebody opened the same page in the browser
window, `respond()` redirects instead.

| Parameter of `make()` | What it does |
|---|---|
| `message` | Shows a message |
| `redirect` | The address to go on to. Without one, the page reads its data again |
| `close` | Closes the modal. With a `redirect`, the page beneath goes there |
| `downloads` | Links to files the person gets |

An ordinary `return redirect()->route('sales.price-lists.index')` with `Inertia::flash('message', …)` works in a modal as well.
noerd turns it into the same answer, and the modal goes on to that page.

A route that writes also has to say why it does so outside a resource, see
[Routes That Write](access.md#routes-that-write).

### The Answers as JSON

If you send a request without `useSetupForm()`, with `sendJson()` of `@noerd/react/runtime` or in a test, you see the answer
itself:

```json
{ "flash": { "message": "Saved" }, "redirect": "/sales/customers/5/edit", "close": false }
```

`redirect` is `null` if the page stays. An answer can also carry `data`. When a write is refused, the body is
`{ "message": "…", "conflict": false }`, with `errors` by field if the input was invalid:

| Status | Meaning |
|---|---|
| 401 | The person is no longer signed in. The page keeps the input, so they can sign in in another tab and save again |
| 403 | The person may not do this |
| 404 | The record does not exist |
| 409 | Somebody else changed the record in the meantime, and `conflict` is `true` |
| 422 | The input is invalid, or a rule of your application refused the write |

The page of a modal is requested with the header `X-Noerd-Frame: modal`, one in a tab of a form with `X-Noerd-Frame: embed`. In
the rare case that your controller needs to know, ask `Noerd\Http\Frame::kind($request)`. It is `null` for the browser window.

## Position and Size

A modal stands in the middle. To show a page as a panel at the right edge instead, say so in the YAML of that page:

```yaml
# app-configs/sales/details/customer-detail.yml
modalPosition: right
fields:
  - field: name
    label: Name
```

The page then opens there from everywhere. The key exists for lists, forms, dialogs, settings, dashboards and custom pages.

A modal is narrow if you open it with `size: 'narrow'` or if it shows a [quick create form](detail-view.md#quick-create). All
others have a button for full screen. The browser remembers that choice for the next modals.

## How Modals Behave

- **Stacking:** A modal can open another one, as often as you like. Only the top one reacts to the keyboard.
- **Closing:** Escape, the close button, a click beside the modal and the back button of the browser close the top one. If it
  holds unsaved input, the person is asked first.
- **Address:** The address bar keeps the page beneath and adds the open modals, such as
  `/sales/customers#modal=/sales/customers/5/edit`. A reload or a copied link opens both again. A picker is not part of it.
- **Leaving:** A link to another page closes all modals.

## Access

A page in a modal is requested like any other. The middleware of its route, `apps:` and `access:` of its YAML and the
permissions of the person all apply, so there is nothing extra to protect. If the person may not open it, a message says so and
the page beneath stays as it is.

[Testing a Write From a Modal](testing.md#testing-a-write-from-a-modal) shows how to test one.
