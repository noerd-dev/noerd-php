# Custom Pages

Most screens are a [list](list-view.md), a [form](detail-view.md), a [dialog](actions.md) or a
[dashboard](dashboards.md), and noerd draws those from YAML. Try them first: a list can group its rows and show tiles, a
form can hold tabs and embedded lists.

A custom page is for the rest: a report, a planning board, a configurator, a record shown together with everything around
it. You write the React component yourself. A PHP class gives it its data, and the methods of that class are what the
page can do.

## Generating a Page

```bash
php artisan noerd:make-custom-page sales-report --app=sales
npm run build
```

The command writes the class, its YAML, the React page and the route line, and adds a navigation entry. The class hands
the page its data in `props()`:

```php
namespace App\CustomPages;

use App\Resources\InvoiceResource;
use Illuminate\Database\Eloquent\Model;
use Noerd\CustomPages\CustomPage;

final class SalesReport extends CustomPage
{
    public function props(?Model $record, array $query = []): array
    {
        return [
            'title' => __('Sales Report'),
            'overdue' => InvoiceResource::where('status', 'overdue')->count(),
        ];
    }
}
```

The page draws it:

```tsx
// resources/js/noerd/pages/sales/SalesReport.tsx
import PageLayout from '@noerd/react/components/page/PageLayout'
import { __ } from '@noerd/react/runtime'

export default function SalesReport({ title, overdue }: { title: string; overdue: number }) {
    return (
        <PageLayout title={title}>
            <p>
                {__('Overdue Invoices')}: {overdue}
            </p>
        </PageLayout>
    )
}
```

The YAML only says who may open the page and where it exists, see [Access & Channels](access.md):

```yaml
# app-configs/sales/custom/sales-report.yml
apps:
  - SALES
channels:
  - screen
```

```php
use App\CustomPages\SalesReport;

Route::middleware(['noerd'])->group(function (): void {
    Route::noerd('sales/sales-report', SalesReport::class);
});
```

The class is found in `app/CustomPages/`, and its name leads to the YAML (`custom/sales-report.yml`) and to the page
(`sales/SalesReport`). Unlike the page of a list or a form, this file must stay: nothing else can draw it.

In `props()` you read records through their resources, as above (see
[the static API](using-resources.md#the-static-api)), or through a service of your own. A resource checks the tenant and
the permission for you. `$query` holds the query string of the address. Format amounts and dates with the
[formatting helpers](formatting.md).

> **Note:** Do not use the deferred props of Inertia. A custom page can also open as a modal, which does not load them.
> Let a [tool](#its-tools) read what takes long, and show a skeleton until it answers.

## A Page of One Record

A page about one customer names the resource in `$resource`, and its route carries `{modelId}`:

```php
final class CustomerFile extends CustomPage
{
    protected ?string $resource = CustomerResource::class;

    public function props(?Model $record, array $query = []): array
    {
        return ['title' => $record->name];
    }
}
```

```php
Route::noerd('sales/customers/{modelId}/file', CustomerFile::class);
```

The route is `sales.customers.file`. The record is read for you: one of another tenant answers 404, one the person may
not read 403. Remove the navigation entry of the generator, because the page needs a record. To open it from the list,
name its route in the list YAML:

```yaml
# app-configs/sales/lists/customers-list.yml
openRecord:
  route: sales.customers.file
  arguments:
    modelId: $id
```

## Its Tools

What a page can do are the public methods you mark with `#[Tool]`. No other method can be called. This tool adds a line
to the `notes` of the customer:

```php
use Noerd\CustomPages\Attributes\Tool;
use Noerd\Resources\Attributes\Input;

#[Tool('Adds a dated note to the customer.', message: 'Note added.')]
public function addNote(Customer $record, #[Input('The note to add.', max: 1000)] string $note): array
{
    $customer = CustomerResource::findOrFail($record->getKey());
    $customer->update(['notes' => now()->toDateString() . ' ' . $note . "\n" . $customer->notes]);

    return ['notes' => $customer->notes];
}

#[Tool('The sum of all open invoices of the customer.', readOnly: true)]
public function openAmount(Customer $record): float
{
    return (float) InvoiceResource::where('customer_id', $record->getKey())
        ->where('status', 'open')
        ->builder()
        ->sum('total');
}
```

A tool runs on the screen. With `mcp` in the `channels:` of the YAML an [assistant](mcp.md) can run it too, as
`{page}_{tool}`: here `customer_file_add_note`, with the record as `id`. The description in `#[Tool]` is what the
assistant reads. The REST API runs no tools, it serves records only.

Mark a tool that changes nothing with `readOnly: true`. Every other tool runs in one database transaction. Write through
a resource, as above, or through a service of your own, so that the same rules hold everywhere.

### Parameters

noerd fills the parameters by their type. A model gets the record of the page, a class or interface comes from the
container, and everything else is input of the call:

- The type is the first rule: `string`, `int`, `float`, `bool`, `array`, a backed enum or a date.
- A parameter without a default that is not nullable is required.
- `#[Input]` adds a description and further rules.
- The caller names it in snake_case, so `$areaId` is `area_id`.

Input that breaks a rule answers 422, with the parameter as the key. MCP and agents also get an input refused that the tool
does not have. On a page of a record no parameter may be called
`$id`, because that is the record.

### Who May Call a Tool

Whoever may open the page may call its read-only tools. A tool that writes needs more:

| Page | A writing tool needs |
|---|---|
| With a `$resource` | The write permission of that record type |
| Without a record | `requires:` in `#[Tool]`, or `access: admin` or `access: profile` in the YAML |

`requires:` names an [action permission](permissions.md) and also narrows a tool of a page with a record. Without a
record and without one of the two, a writing tool is refused for everybody, and `noerd:lint` reports it.

### Answering

The return value of a tool goes back to the caller. To tell the person something, use `message:` for a fixed text, or
`answer()` for one that depends on what happened. Its second argument leads to another page:

```php
$this->answer(__('The customer was copied.'), route('sales.customers.file', ['modelId' => $copy->id], false));
```

## Calling the Tools from React

The page gets its tools in the prop `custom`. `useCustomPage()` offers them by the name of the PHP method:

```tsx
import { useState } from 'react'
import PageLayout from '@noerd/react/components/page/PageLayout'
import Button from '@noerd/react/components/ui/Button'
import TextArea from '@noerd/react/components/ui/TextArea'
import { useCustomPage, type CustomPageProps } from '@noerd/react/hooks'
import { __ } from '@noerd/react/runtime'

type Answers = { addNote: { notes: string }; openAmount: number }

export default function CustomerFile({ title, custom }: { title: string; custom: CustomPageProps<'addNote' | 'openAmount'> }) {
    const page = useCustomPage<Answers>(custom)
    const [note, setNote] = useState('')

    return (
        <PageLayout title={title}>
            <Button onClick={() => page.openAmount.run()}>{__('Open Amount')}</Button>
            {page.openAmount.data !== null && <p>{page.openAmount.data}</p>}

            {page.addNote.available && (
                <>
                    <TextArea value={note} onChange={setNote} />
                    {page.addNote.errors.note && <p>{page.addNote.errors.note}</p>}
                    <Button loading={page.addNote.processing} onClick={() => page.addNote.run({ note })}>
                        {__('Add note')}
                    </Button>
                </>
            )}
        </PageLayout>
    )
}
```

After a tool that writes, the page reads its props again, and so do the pages embedded in it.

| Of a tool | What it is |
|---|---|
| `run(input)` | Calls the tool and returns its answer, or null when it did not run; asks the `confirm` question first |
| `available` | Whether the person may call it; leave the button out when not |
| `processing` | Whether a call is running |
| `errors` | The validation errors of the last call, by parameter |
| `data` | What the last call answered |
| `url(input)` | The address of a read-only tool, for a download link |

## Files

A read-only tool can return a file. Return a `Download` and link to the address of the tool:

```php
use Noerd\Resources\Download;

#[Tool('The invoices of the customer as a CSV file.', readOnly: true)]
public function exportInvoices(Customer $record, int $year): Download
{
    return Download::of("invoices-{$year}.csv", $this->invoiceCsvService->of($record, $year), 'text/csv');
}
```

```tsx
<a href={page.exportInvoices.url({ year: 2026 })} download>
    {__('Export')}
</a>
```

See [Handing Out a File](actions.md#handing-out-a-file) for the other ways to make a `Download`. Over MCP the answer is a
link that works for an hour.

A tool takes a file as a parameter typed `Illuminate\Http\UploadedFile`, narrowed with
`#[Input(accept: ['csv'], maxSize: 2048)]` (kilobytes). The page uploads the file first and hands the tool its reference:

```tsx
import { sendUploads } from '@noerd/react/components/upload/uploads'

// urls.upload is route('noerd.uploads.store', [], false)
const [upload] = await sendUploads([file], { url: urls.upload, kind: 'file' })
await page.importInvoices.run({ file: upload.reference })
```

## Embedding Lists and Forms

You do not have to rebuild a form or a list on your page. Hand the page its address and embed it:

```php
'urls' => [
    'form' => route('sales.customers.edit', ['modelId' => $record->getKey()], false),
    'invoices' => route('sales.invoices.index', ['customer_id' => $record->getKey()], false),
    'newInvoice' => route('sales.invoices.create', ['customer_id' => $record->getKey()], false),
],
```

```tsx
import EmbeddedPage from '@noerd/react/components/EmbeddedPage'
import { useSurface } from '@noerd/react/hooks'

const surface = useSurface()

<EmbeddedPage url={urls.form} fieldsOnly />
<EmbeddedPage url={urls.invoices} />
<Button onClick={() => surface.follow({ url: urls.newInvoice, modal: true }, { onClose: () => void surface.reload() })}>
    {__('New Invoice')}
</Button>
```

`fieldsOnly` leaves out the title and the buttons around the form. `useSurface()` opens any page as a modal, see
[Modals & Frames](modal.md).

## Writing Records from the Page

A board that moves invoices from one status to the next needs no tool per step. Name the resources the page works with,
and it can use their create, update, delete and actions directly:

```php
final class InvoiceBoard extends CustomPage
{
    protected array $resources = [InvoiceResource::class, CustomerResource::class];
}
```

```tsx
import { usePageResources } from '@noerd/react/hooks'

const resources = usePageResources<'invoice' | 'customer'>(custom)

await resources.invoice.update(invoice.id, { status: 'paid' })
await resources.invoice.run('send_invoice', invoice.id)

resources.customer.pick((id) => void resources.invoice.create({ customer_id: id }))
```

The keys are those of the resources; the one of `$resource` is included. The rules and permissions are those of the forms.
Each write answers whether it worked and reads the page again.

| Of a resource | What it does |
|---|---|
| `create(data)` | Creates a record |
| `update(id, data, options)` | Changes the fields you name; `quiet: true` does not read the page again, `version` refuses to overwrite a change somebody else made meanwhile |
| `remove(id, options)` | Asks first, then deletes; takes `quiet` too |
| `run(action, id)` | Runs an action or opens a dialog of the resource |
| `pick((id, values) => …)` | Opens the list as a picker and hands over the chosen row |
| `mayCreate`, `mayUpdate`, `mayDelete`, `offers(action)` | What the person may do |
| `processing`, `errors`, `errorsOf(id)`, `conflict` | The state of the last write |

## Pages of the Person

A page about the account of the signed-in person, such as their connected devices, belongs to the profile. Its YAML says
`access: profile` and names no `apps:`:

```yaml
# app-configs/sales/custom/my-devices.yml
access: profile
channels:
  - screen
```

```php
use App\CustomPages\MyDevices;
use Noerd\Helpers\RoutePrefix;

Route::prefix(RoutePrefix::path('profile'))->middleware(['noerd'])->group(function (): void {
    Route::noerd('my-devices', MyDevices::class)->name('sales.my-devices');
});
```

Everybody who is signed in may open it and call its tools, whatever apps they have. The sidebar shows the navigation of
the profile, where you add the [entry](navigation.md#setup-and-profile-navigation). In React, build the page from
`ProfilePage` and `ProfileSection` (`@noerd/react/components/profile/…`) so that it looks like the others.

> **Warning:** `access: profile` checks only that somebody is signed in. Read and write nothing but the data of
> `$this->user()`, and answer 404 when a tool is handed the id of something that is not theirs.

## Testing

A custom page is tested over HTTP. The route of a tool is the route of the page plus `.tool`:

```php
use Inertia\Testing\AssertableInertia as Assert;

it('adds a note to the customer', function (): void {
    $user = actingAsNoerdUserForApp('SALES');
    $customer = Customer::factory()->create(['tenant_id' => $user->selected_tenant_id]);

    $this->get(route('sales.customers.file', ['modelId' => $customer->id]))
        ->assertInertia(fn (Assert $page) => $page
            ->component('sales/CustomerFile')
            ->has('custom.tools.addNote'));

    $this->postJson(route('sales.customers.file.tool', ['modelId' => $customer->id, 'tool' => 'add_note']), ['note' => 'Called back'])
        ->assertOk()
        ->assertJsonPath('flash.message', 'Note added.');

    expect($customer->fresh()->notes)->toContain('Called back');
});
```

A read-only tool answers GET, a writing one POST. `allowOnlyReading()` proves that a person without the write
permission is refused, see [Testing](testing.md).

## Options

Besides `props()`, `$resource` and `$resources`, a class can name another YAML than the one that follows from its name
(`protected ?string $yaml = 'sales::customer-overview';`). In a tool, `$this->user()` is the person of the call and
`$this->context()` the context for the [`ResourceGateway`](using-resources.md).

The YAML takes `apps`, `access` (`admin`, `members` or `profile`), `channels` (`screen`, `mcp`) and `modalPosition`
(`center` or `right`).

| `#[Tool]` | What it does |
|---|---|
| `description` | What the tool does; an assistant reads it |
| `readOnly` | The tool changes nothing |
| `confirm` | `true` asks "Are you sure?", a text asks that question |
| `destructive` | Marks a step that cannot be undone |
| `message` | What the person is told after it ran |
| `requires` | The action permission it needs |
| `channels` | Fewer channels than the YAML opens, for example `['screen']` |

| `#[Input]` | What it does |
|---|---|
| `description` | What the value means |
| `min`, `max` | The smallest and largest number, or the length of a text |
| `format`, `pattern` | `email`, `url` and the like, or a regular expression |
| `rules` | Further Laravel rules |
| `accept`, `maxSize` | The extensions and the size in kilobytes of a file |
