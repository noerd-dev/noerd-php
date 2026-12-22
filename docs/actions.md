# Actions, Dialogs & Lookups

A form creates, changes and deletes a record without any code of yours. For everything else a person does with it, such
as sending an invoice, importing a file or adding up the revenue, you write a small class: an action, a dialog or a
lookup.

You write the class once. A button of your screen runs it in the browser, and the same class becomes a tool for an
assistant over [MCP](mcp.md) and for your [AI agents](agents.md). The [REST API](rest-api.md) offers records only and
runs none of them.

| You want to | Write |
|---|---|
| Create, change or delete a record | Nothing. The [resource](resources.md) does it |
| Do something at once | An [action](#writing-an-action) |
| Ask for input first, then do something | A [dialog](#writing-a-dialog) |
| Read a value or hand out a file, without changing anything | A [lookup](#lookups) |

Ask yourself first whether a changed field would do. Marking an invoice as paid is an update of its `status`, not an
action.

## Actions and Dialogs

### Writing an Action

An action runs as soon as somebody presses its button. Generate one for the invoices:

```bash
php artisan noerd:make-action RemindCustomer --resource=invoice
```

The class names its resource, describes itself in a sentence and does its work in `handle()`:

```php
namespace App\Actions;

use App\Mail\InvoiceReminder;
use App\Models\Invoice;
use App\Resources\InvoiceResource;
use Illuminate\Support\Facades\Mail;
use Noerd\Resources\Action;

final class RemindCustomer extends Action
{
    protected string $resource = InvoiceResource::class;

    public function description(): string
    {
        return 'Reminds the customer of an unpaid invoice by e-mail.';
    }

    public function handle(Invoice $invoice): void
    {
        Mail::to($invoice->customer->email)->send(new InvoiceReminder($invoice));

        $this->answer(__('The reminder was sent.'));
    }
}
```

Then name it on a screen, by the class name in snake_case:

```yaml
# app-configs/sales/details/invoice-detail.yml
actions:
  - label: Send Reminder
    icon: mail
    action: remind_customer
```

The form of an invoice now has the button "Send Reminder". It runs `handle()`, shows the message and reads the invoice
again. If the form is open for MCP, an assistant finds the tool `remind_customer` with your description.

There is nothing to register. noerd finds the classes in `app/Actions`, `app/Dialogs` and `app/Lookups`, and in the same
folders below `src/` of a module. A name may exist only once in the installation.

### Writing a Dialog

A dialog asks for something before it runs. It is an action with a form:

```bash
php artisan noerd:make-dialog SendInvoice --resource=invoice
```

The command writes the class and the YAML of its form, both with an example field. Fill them in:

```yaml
# app-configs/sales/dialogs/send-invoice-dialog.yml
title: Send Invoice
saveLabel: Send
channels:
  - screen
  - mcp
fields:
  - field: email
    label: Email
    type: email
    required: true
    span: 12
  - field: message
    label: Message
    type: textarea
    description: Text above the invoice in the mail.
    span: 12
```

```php
namespace App\Dialogs;

use App\Mail\InvoiceMail;
use App\Models\Invoice;
use App\Resources\InvoiceResource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Mail;
use Noerd\Resources\Dialog;

final class SendInvoice extends Dialog
{
    protected string $resource = InvoiceResource::class;

    public function description(): string
    {
        return 'Sends an invoice by e-mail.';
    }

    public function defaults(?Model $record): array
    {
        return ['email' => $record?->customer->email];
    }

    public function handle(Invoice $invoice, string $email, ?string $message = null): void
    {
        Mail::to($email)->send(new InvoiceMail($invoice, $message));

        $this->answer(__('The invoice was sent to :email.', ['email' => $email]));
    }
}
```

A screen names it with `dialog:` instead of `action:`:

```yaml
# app-configs/sales/details/invoice-detail.yml
actions:
  - label: Send
    icon: send
    dialog: send_invoice
```

The button opens the form with the address of the customer filled in. "Send" checks the input and runs `handle()`. An
assistant sends the same fields as the input of its tool.

![The dialog that sends an invoice, with the address filled in](https://noerd.dev/assets/dialog.png)

### The Parameters of `handle()`

`handle()` returns nothing. noerd fills its parameters by their type:

| Parameter | What it gets |
|---|---|
| The model of the resource, `Invoice $invoice` | The record |
| Another class, `InvoiceService $invoiceService` | The service from the container |
| Anything else, `string $email` (dialogs only) | The field of that name. `$dueDate` is the field `due_date` |
| `array $data` (dialogs only) | All fields at once |

With the model as a parameter the step runs on one record. Leave it out for a step that concerns the whole list, such as
an import. The person who runs it is `$this->user()`.

`handle()` runs in a database transaction. An exception undoes everything it wrote.

### Placing a Step on a Screen

A step exists where a YAML names it. If no screen names it, nobody can run it.

```yaml
# app-configs/sales/lists/invoices-list.yml
actions:
  - label: Import
    dialog: import_invoices
columns:
  - field: number
    label: Number
  - field: action
    actions:
      - label: Send
        dialog: send_invoice
bulkActions:
  - label: Send Reminder
    action: remind_customer
```

| Place | Runs on | More |
|---|---|---|
| `actions:` of a form | The record | [Buttons](detail-view.md#buttons) |
| `actions:` of a list | No record | [List View](list-view.md) |
| The column `action` of a list | The record of the row | [List View](list-view.md) |
| `bulkActions:` of a list | Every ticked record, see [Running on Many Records](#running-on-many-records) | [List View](list-view.md) |
| A button of the quick menu | The record the button names, or none | [Top Bar & Shell](shell.md) |

A navigation entry opens a dialog through its route:

```yaml
# app-configs/sales/navigation.yml
blocks:
  - title: Sales
    entries:
      - title: Import Invoices
        route: sales.invoices.type-dialog
        arguments:
          dialog: import_invoices
        in: modal
```

A step exists on the channels of the screen that names it, and a dialog only on those its own YAML names as well. To
offer a step to assistants alone, see [Access & Channels](access.md).

## The Input of a Dialog

The dialog YAML defines the input, for people and clients alike. It takes the [field types](field-types.md) of a form
with their rules (`required`, `min`, `max`, `pattern`, `showIf`, …):

| Field | Parameter |
|---|---|
| `text`, `textarea`, `email` | `string` |
| `number`, `currency` | `int` or `float` |
| `checkbox`, `toggle` | `bool` |
| `date`, `datetime` | `CarbonImmutable` or `string` |
| `select`, `radio` | `string`, or an enum backed by the values |
| A relation field such as `customerRelation` | `int`, the id |
| `file` | `TemporaryUpload`, see [Taking a File](#taking-a-file) |

Make the parameter of a field that may stay empty nullable: `?string $message = null`. `description:` of a field tells a
client what to send. A `readOnly` field is shown, but is no input. A client that sends a field the dialog does not take is
refused, and so is an unknown input of a lookup or an action.

Rules a YAML cannot express go into `handle()`. The message appears at the field you name:

```php
throw ValidationException::withMessages(['email' => __('This address is blocked.')]);
```

### Start Values

A dialog starts with the values of its record where the names match, then with every `default:` of the YAML, then with
what `defaults()` returns. A client may leave out a required field that has a start value.

A button can hand something over with `arguments:`. Read it in `defaults()`:

```php
public function defaults(?Model $record): array
{
    return ['customer_id' => $this->argument('customer_id')];
}
```

### Sharing a Form

A dialog finds its YAML by its class name: `SendInvoice` is `dialogs/send-invoice-dialog.yml`. When several dialogs ask
for the same, name the file:

```php
protected ?string $yaml = 'sales::mail-dialog';
```

## Answering

Without an answer the screen reads its data again, and a client gets the record. Call `$this->answer()` to say more:

```php
$this->answer(
    __('The portal access was created.'),
    lines: [['label' => __('Password'), 'value' => $password, 'secret' => true]],
);
```

| Argument | What happens |
|---|---|
| `message` | The person reads it once |
| `record` | The screen goes on to this record, for example to a copy |
| `data` | Facts for a client, as an array |
| `counts` | Numbers added up over many records, see [Running on Many Records](#running-on-many-records) |
| `lines` | Shown once in a box, for example a password. `secret` adds the hint to hand it on now |
| `url` | The screen goes on to this address |
| `file` | The person gets this file, see [Handing Out a File](#handing-out-a-file) |

To refuse, throw a `Noerd\Resources\ResourceRefusedException` with the reason.

### Asking First

`$confirm` asks before the step runs. An assistant is told to ask the person as well.

```php
protected bool|string $confirm = 'Send a reminder to the customer?';
```

With `true` the question is "Are you sure?".

The question belongs to the class, so every button asks it. A `confirm:` next to `action:` or `dialog:` in a YAML does
nothing.

### When a Step Cannot Run Now

Return the reason from `unavailable()`:

```php
public function unavailable(?Model $record): ?string
{
    return $record?->status === 'paid' ? __('The invoice is paid already.') : null;
}
```

The button of the form is disabled and shows the reason, an open dialog has no send button, and any other attempt is
refused with it. You do not repeat the rule as a `showIf` in the YAML.

## Who May Run a Step

Whoever runs a step needs access to the screen that names it and the permission to change records of the resource. Name
another operation when that does not fit:

```php
use Noerd\Resources\Operation;

protected Operation $permission = Operation::Create;
```

The operations are `List`, `Get`, `Create`, `Update` and `Delete`. A step that deserves a permission of its own requires
a [named action](permissions.md#named-actions) in addition:

```php
protected ?string $requires = 'approve_invoices';
```

A person without the permission sees no button, and no other channel runs the step for them.

## Running on Many Records

Allow a step for ticked rows with `$bulk` and name it under `bulkActions:` of the list:

```php
protected bool $bulk = true;

public function handle(Invoice $invoice): void
{
    Mail::to($invoice->customer->email)->send(new InvoiceReminder($invoice));

    $this->answer('{1} One reminder was sent.|[2,*] :count reminders were sent.', counts: ['sent' => 1]);
}
```

`handle()` runs once per record, for up to 500 records. When one of them is refused, the others still run, and the
person reads how many were done and why the rest was not. The numbers in `counts` are added up. The message is then a
translation key, so pass it without `__()`.

A dialog asks once and runs with the same input for every record.

## Chaining Dialogs

A procedure of several steps is a chain of dialogs. Name the next one with `then()`:

```php
public function handle(Customer $customer, string $email): void
{
    $password = $this->portalService->grantAccess($customer, $email);

    $this->answer(__('The portal access was created.'), lines: [
        ['label' => __('Password'), 'value' => $password, 'secret' => true],
    ]);
    $this->then(ChoosePriceList::class, $customer);
}
```

The next dialog opens in the same window, with the answer shown once above its form. An assistant reads the name of the
next tool in the answer. If the person may not run the next dialog, the chain ends here.

The third parameter of `then()` passes arguments, which the next dialog reads with `$this->argument()`. Only a dialog
can follow a dialog, and a run on many records ignores `then()`.

## A Dialog Without a Resource

Some procedures belong to no single type of record, for example one that creates a customer together with a first
invoice. Leave `$resource` out:

```bash
php artisan noerd:make-dialog OnboardCustomer --app=sales
```

```php
namespace App\Dialogs;

use App\Resources\CustomerResource;
use App\Resources\InvoiceResource;
use Noerd\Resources\Dialog;

final class OnboardCustomer extends Dialog
{
    public function description(): string
    {
        return 'Creates a customer together with the first invoice.';
    }

    public function handle(string $name, string $email, float $total): void
    {
        $customer = CustomerResource::create(['name' => $name, 'email' => $email]);
        $invoice = InvoiceResource::create(['customer_id' => $customer->id(), 'total' => $total]);

        $this->answer(__('The customer was created.'));
        $this->then(SendInvoice::class, $invoice->id());
    }
}
```

Such a dialog is a page of its own. The command adds the route line and, if you agree, a navigation entry:

```php
Route::noerd('sales/onboarding', OnboardCustomer::class);
```

No screen stands above it, so its YAML has to say who may use it and where:

```yaml
# app-configs/sales/dialogs/onboard-customer-dialog.yml
title: New Customer
saveLabel: Create
apps:
  - SALES
channels:
  - screen
  - mcp
fields:
  - field: name
    label: Name
    type: text
    required: true
  - field: email
    label: Email
    type: email
    required: true
  - field: total
    label: Total of the First Invoice
    type: currency
    required: true
```

Open it with its route, for example `route: sales.onboarding`, and not with `dialog:`. It runs on no record, so `$bulk`
and `$permission` do not apply, but `$requires` does. The channel `agent` is not open to it yet.

> **Note:** Write through the [static API of your resources](using-resources.md#the-static-api), as above. It checks the
> permission for every record. A model or a service you call directly does not.

## Steps That Take Long

A step runs while the person waits. Move work that takes longer into a job and say that it has started:

```php
public function handle(Customer $customer): void
{
    RecalculateRevenue::dispatch($customer->id)->afterCommit();

    $this->answer(__('The revenue is being calculated in the background.'));
}
```

The job runs in the same [tenant](tenants.md). Let it store its result on the record, where the form and the list can
show it.

## Lookups

A lookup answers a question about your data: how much revenue a customer brings, which customers look alike, the PDF of
an invoice. It changes nothing.

```bash
php artisan noerd:make-lookup CustomerRevenue --resource=customer
```

```php
namespace App\Lookups;

use App\Models\Customer;
use App\Resources\CustomerResource;
use Noerd\Resources\Attributes\Input;
use Noerd\Resources\Lookup;

final class CustomerRevenue extends Lookup
{
    protected string $resource = CustomerResource::class;

    public function description(): string
    {
        return 'The invoiced revenue of a customer in a year.';
    }

    public function handle(Customer $customer, #[Input('This year when left out.', min: 2000)] ?int $year = null): float
    {
        return (float) $customer->invoices()->whereYear('due_date', $year ?? now()->year)->sum('total');
    }
}
```

`handle()` returns the value. Its parameters are filled like those of an action, and the remaining ones are the input. A
lookup has no YAML, so the PHP type is the rule: `?int $year = null` is an optional whole number. The attribute
`#[Input]` adds a description and the rules `min`, `max`, `format`, `pattern`, `rules`, `accept` and `maxSize`.

With the model as a parameter a lookup reads one record. Without it, it reads the whole type. Whoever may read the
records may run it.

### Showing a Lookup

Like a step, a lookup runs only where a screen names it. This form shows the revenue in a field:

```yaml
# app-configs/sales/details/customer-detail.yml
fields:
  - field: name
    label: Name
    type: text
  - type: lookup
    label: Revenue This Year
    lookup: customer_revenue
    valueType: currency
    span: 3
lookups:
  - find_similar_customers
```

| Where | For |
|---|---|
| A field with `type: lookup` | A value in a form, see [Field Types](field-types.md#lookup) |
| `count:` with `lookup` | The number of a [relation tile](detail-view.md#counting-something-else), a tab, a [navigation entry](navigation.md) or a [dashboard card](dashboards.md) |
| `summary:` with `lookup` | The summary row of a [list](list-view.md). Such a lookup extends `Noerd\Resources\ListLookup`, and its `handle()` gets the query of the listed rows as `Builder $rows` |
| A button with `lookup:` | A file, opened in a new tab |
| `lookups:` of a list or form | Assistants and agents only. The screen shows nothing |

For an assistant a lookup is a read-only tool, which it may use without asking first.

## Files

### Taking a File

A field `type: file` takes an upload:

```yaml
# app-configs/sales/dialogs/import-customers-dialog.yml
title: Import Customers
saveLabel: Import
channels:
  - screen
  - mcp
fields:
  - field: file
    label: File
    type: file
    accept: csv,xlsx
    maxSize: 10240
    required: true
    span: 12
```

```php
use App\Resources\CustomerResource;
use App\Services\CustomerImportService;
use Noerd\Resources\Dialog;
use Noerd\Resources\Operation;
use Noerd\Uploads\TemporaryUpload;

final class ImportCustomers extends Dialog
{
    protected string $resource = CustomerResource::class;

    protected Operation $permission = Operation::Create;

    public function description(): string
    {
        return 'Imports customers from a spreadsheet.';
    }

    public function handle(TemporaryUpload $file, CustomerImportService $customerImportService): void
    {
        $count = $customerImportService->import($file->getRealPath());

        $this->answer(__(':count customers were imported.', ['count' => $count]));
    }
}
```

`TemporaryUpload` is an `UploadedFile` of Laravel. It is deleted after the step, so store what you want to keep.
`maxSize` is in kilobytes. An assistant sends the file as `name` and `content_base64`.

### Handing Out a File

Return a `Download` from a lookup, or pass it to `answer()` when making the file changes something:

```php
use Noerd\Resources\Download;

final class PrintInvoice extends Lookup
{
    protected string $resource = InvoiceResource::class;

    public function description(): string
    {
        return 'The invoice as a PDF.';
    }

    public function handle(Invoice $invoice, InvoicePdfService $invoicePdfService): Download
    {
        return Download::of("{$invoice->number}.pdf", $invoicePdfService->render($invoice))->inline();
    }
}
```

```yaml
# app-configs/sales/details/invoice-detail.yml
actions:
  - label: Print
    icon: printer
    lookup: print_invoice
```

You need no download route. An assistant gets a link that works for an hour.

| Method | The file comes from |
|---|---|
| `Download::of($name, $contents)` | A string |
| `Download::write($name, fn (string $path) => …)` | Your closure, which writes it to the path |
| `Download::file($path, $name)` | The disk. With `temporary: true` it is deleted after it was sent |

The type follows from the extension of the name, or pass it as `$mime`. `->inline()` shows a PDF, an image, a text, an
MP4 or an MP3 in the browser. Every other type is saved.

## Checking Your Steps

`php artisan noerd:lint` reports a screen that names a step nobody wrote, an `action:` that is a dialog, a dialog
without its YAML and an entry of `bulkActions:` without `$bulk`. `php artisan noerd:channels -v` lists what every
channel offers. See [Commands](commands.md).

To run a step from your own code or a test, see [Using Resources in Code](using-resources.md).

## Reference

These properties belong to an action or a dialog. A lookup has only `$resource`.

| Property | Default | What it does |
|---|---|---|
| `$resource` | | The resource it belongs to. Only a dialog may leave it out |
| `$permission` | `Operation::Update` | The operation the person needs the permission for |
| `$requires` | `null` | A named action the person needs in addition |
| `$bulk` | `false` | May run on the ticked rows of a list |
| `$confirm` | `false` | Asks before it runs: the question, or `true` for "Are you sure?" |
| `$destructive` | `false` | Marks a step that cannot be undone. Its question gets a red button, and an assistant is warned |
| `$channels` | `null` | The only channels it can work on, for example `[ResourceContext::SCREEN]` when it needs the session of the browser |
| `$yaml` | `null` | The form of a dialog, when it is not named after the class |

| Method | What it does |
|---|---|
| `description()` | Tells an assistant what the class does. Write it in English |
| `handle()` | Does the work |
| `unavailable($record)` | The reason why it cannot run now, or `null` |
| `defaults($record)` | The start values of a dialog |
| `$this->answer()` | Tells the person or the client what happened |
| `$this->then()` | Opens the next dialog |
| `$this->argument($key)` | What the button or the previous dialog handed over |
| `$this->user()` | The person who runs it |
