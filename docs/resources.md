# Resources

A resource is one type of record in your application: customers, invoices, employees. It is a small PHP class that names
an Eloquent model. Together with two YAML files, one for the list and one for the form, it gives you the pages of the
record, a [REST API](rest-api.md), the tools an assistant uses over [MCP](mcp.md) and those of your [AI
agents](agents.md).

All of them read and write a record through its resource. A rule you write once, in the class or in the YAML, holds for
the form, for an API client and for an assistant alike.

```php
namespace App\Resources;

use App\Models\Customer;
use Noerd\Resources\ModelResource;

class CustomerResource extends ModelResource
{
    public static function model(): string
    {
        return Customer::class;
    }
}
```

This resource is complete. noerd finds the class by itself, takes the fields from the `customers` table and the screens
from the YAML files named after the model.

## Generating a Resource

Create the model and its table first. Then let the generator read the columns:

```bash
php artisan noerd:make-resource Customer --app=sales
```

It writes everything a type of record needs:

| What | File |
|---|---|
| The resource class | `app/Resources/CustomerResource.php` |
| The list | `app-configs/sales/lists/customers-list.yml` |
| The form | `app-configs/sales/details/customer-detail.yml` |
| The pages of both | `CustomersList.tsx` and `CustomerDetail.tsx` in `resources/js/noerd/pages/sales/` |
| The route line | `Route::noerd('sales/customers', CustomerResource::class);` in `routes/web.php` |
| The navigation entry | `app-configs/sales/navigation.yml`, after asking you |

A file that exists is kept unless you confirm that it should be overwritten. In a [module](creating-modules.md) the
files go into the folders of the module, the class into `src/Resources/`.

Every record belongs to a tenant, so the model uses the trait `NoerdModel` and its table has a `tenant_id` column. The
command tells you when one of them is missing (see [Tenants](tenants.md) and [Bringing an Existing Table
Along](#bringing-an-existing-table-along)).

## How a Resource Finds Its Screens

The model gives the screens their name. `Customer` belongs to `lists/customers-list.yml` and
`details/customer-detail.yml` in the app folder of the project or module that holds the class. For other names, set them
in the class. `false` says that there is no such screen:

```php
protected string|false|null $listYaml = 'sales::key-accounts-list';

protected string|false|null $detailYaml = false;
```

The class gives the resource its key: `CustomerResource` is `customer`, `SalesLeadResource` is `sales_lead`. The key
names the resource in a YAML, over REST and over MCP, and exists once in an installation. noerd looks for resources in
`app/Resources` and in the `src/Resources` folder of every module, subfolders included. A class without any screen is
ignored.

The two YAML files decide what everybody sees and changes:

- The list returns the fields of its `columns`, see [List View](list-view.md).
- The form reads and writes its `fields`, see [Detail View](detail-view.md).
- `channels:` says where each of them exists: `screen`, `api`, `mcp`, `agent`. The generator opens `screen` and `mcp`,
  see [Access & Channels](access.md).
- `about:` tells an assistant in a sentence what the records are.

## Fields

Every column of the table is a field of the resource. The field takes its type and its rules from the column and the
model:

| The column | The field |
|---|---|
| Its type and the cast of the model | `string`, `integer`, `number`, `boolean`, `date`, `datetime`, or `map` for JSON |
| A string-backed enum cast or an `enum` column | One of its values |
| `NOT NULL` without a default | Required |
| `NOT NULL` with a default, in the table or in `$attributes` of the model | May be left out, but not emptied |
| Nullable | May be empty |
| `varchar(100)` | At most 100 characters |
| A foreign key to the table of another resource | The id of such a record in the same tenant |
| `created_at`, `updated_at` | Read-only |

Some columns are no fields: the primary key (always read as `id`), `tenant_id`, `deleted_at` and the attributes your
model lists in `$hidden`. The JSON column `custom_attributes` is read and written by key, for example `field:
custom_attributes.shelf`.

Attributes in `$guarded` can be read, but not written.

> **Note:** Use `$guarded` in your models, not `$fillable`. A model with only `$fillable` guards every attribute, so
> none of its fields could be written. `noerd:lint` reports it.

A new column is a field at once, but nobody reads or writes it until a list or a form names it.

### Adjusting Fields

What the table cannot say stands in `contract()`, as lists of column names:

```php
public static function contract(): array
{
    return [
        'internal' => ['legacy_number'],
        'readOnly' => ['revenue'],
        'createOnly' => ['email'],
        'filterable' => ['status'],
    ];
}
```

| Key | The column |
|---|---|
| `internal` | Is no field. No channel reads or writes it, whatever a YAML says |
| `readOnly` | Is read everywhere and written only by your code |
| `createOnly` | Is written with a new record and never changed afterwards, even when the model guards it |
| `writeOnly` | Is written and always reads as `null` |
| `filterable` | Narrows the list as a filter. The columns a list YAML names in `filters:` or `scopes:` do so already |

`contract()` holds a few more keys, such as the operations a resource offers. They are listed under [Keys of
`contract()`](#keys-of-contract).

### Secrets

A column whose name looks like a secret, such as `password`, `api_key` or `client_secret`, is write-only until you
decide. `noerd:lint` reports it until you list it under `writeOnly`, under `internal`, or under `readOnly` when it may
be read.

A write-only field reads as `null` and cannot be searched, sorted or filtered. An empty value sent for it keeps the
stored one, so a form that leaves the password blank changes nothing.

Names that speak about a secret, such as `token_count` or `token_expires_at`, are ordinary columns. Add names of your
own or exceptions under `secret_names` in `config/noerd.php`.

### Declaring the Fields by Hand

A resource whose input is not its table names every field itself. With `fields` in `contract()` it reads nothing off the
table and nothing off the screens:

```php
public static function contract(): array
{
    return [
        'fields' => [
            'customer_id' => ['type' => 'reference', 'resource' => 'customer', 'required' => true, 'createOnly' => true, 'filterable' => true],
            'status' => ['type' => 'enum', 'values' => ['draft', 'sent', 'paid'], 'sortable' => true],
            'total' => ['type' => 'number', 'min' => 0, 'required' => true],
            'currency' => ['type' => 'string', 'options' => 'currencies'],
            'reminder.days' => ['type' => 'integer', 'nullable' => true],
        ],
    ];
}
```

`options` names a [picklist](custom-fields.md#picklists), and `reminder.days` is a key of the JSON column `reminder`.
The lists of the previous section do not go together with `fields`: each field carries its own flags. `'fields' =>
false` declares a resource without any input. All types and rules are listed under [Types and Rules of a
Field](#types-and-rules-of-a-field).

## Computed Values

A list or a form may name a value no column holds. An accessor of the model answers it:

```php
use Illuminate\Database\Eloquent\Casts\Attribute;

// App\Models\Invoice
protected function isOverdue(): Attribute
{
    return Attribute::get(fn (): bool => $this->status !== 'paid' && $this->due_date?->isPast());
}
```

```yaml
# app-configs/sales/lists/invoices-list.yml
columns:
  - field: number
    label: Number
  - field: is_overdue
    label: Overdue
    type: bool
```

When the value needs a service, or belongs to the application rather than to the model, answer it in the resource:

```php
public function currentValue(Model $record, string $field): mixed
{
    return $field === 'open_total'
        ? $this->invoiceService->openTotalOf($record)
        : parent::currentValue($record, $field);
}
```

Such a field is read-only. Its type follows the `type` in the YAML, and its `helpText` explains it to an assistant. A
field only a condition reads (`showIf: is_overdue`) works the same way. `noerd:lint` warns about a name nothing answers.

A form can also send a value no column holds, for example the recipients of a message. That takes a field type of your
own that says what it writes, see [Custom Fields](custom-fields.md#a-value-no-column-holds). Your resource then finds
the value in `performCreate()` and `performUpdate()`.

## Start Values

A fixed start value stands in the form as `default:`. One that depends on data comes from the resource:

```php
public function defaults(array $given = []): array
{
    return [
        'due_date' => now()->addDays(SalesSettings::forTenant()->payment_days)->toDateString(),
    ];
}
```

`$given` holds what is known already: the values a client sent, or on the screen the parameters of the address. Start
values count everywhere. An API client that sends no `due_date` gets the same one as the form.

## Reactions

A form can fill in fields while a person is still typing, for example the due date once the customer is chosen. Return
such rules from `reactions()`, by the field that triggers them:

```php
public function reactions(): array
{
    return [
        'customer_id' => fn (array $values): array => [
            'due_date' => $this->paymentTermsService->dueDateFor($values['customer_id']),
        ],
    ];
}
```

Nothing is saved. A client can ask for the same preview over REST and MCP. See [Detail
View](detail-view.md#filling-in-while-editing) for the details.

## Writing Records

A `ModelResource` writes to the model directly. Override `performCreate()`, `performUpdate()` or `performDelete()` when
more should happen:

```php
use App\Models\Invoice;
use App\Services\InvoiceNumberService;
use Illuminate\Database\Eloquent\Model;
use Noerd\Resources\ModelResource;
use Noerd\Resources\ResourceRefusedException;

class InvoiceResource extends ModelResource
{
    public function __construct(private readonly InvoiceNumberService $invoiceNumberService) {}

    public static function model(): string
    {
        return Invoice::class;
    }

    public static function contract(): array
    {
        return ['readOnly' => ['number']];
    }

    public function performCreate(array $data): Model
    {
        $data['number'] = $this->invoiceNumberService->next();

        return parent::performCreate($data);
    }

    public function performUpdate(Model $record, array $data): Model
    {
        if (($data['status'] ?? null) === 'sent' && $record->customer->email === null) {
            throw new ResourceRefusedException(__('The customer has no e-mail address.'));
        }

        return parent::performUpdate($record, $data);
    }
}
```

`$data` holds validated values. On an update these are only the fields that were sent, so check whether a key exists.
The permission is checked before. Everything runs in one database transaction, so an exception stores nothing. Dispatch
jobs with `->afterCommit()`.

To refuse a write, throw one of these:

- `Illuminate\Validation\ValidationException` with the name of a field shows the message at that field.
- `Noerd\Resources\ResourceRefusedException` shows a message for the whole record.

An exception of your own does the same as the second one when it implements `Noerd\Resources\RefusesResourceOperation`.

### Writing Through a Service

When jobs, imports or a public website write the same records, put the logic into a service and let the resource call
it. Extend `Noerd\Resources\Resource`, which has no writing of its own:

```php
use Noerd\Resources\Resource;

class InvoiceResource extends Resource
{
    public function __construct(private readonly InvoiceService $invoiceService) {}

    public static function model(): string
    {
        return Invoice::class;
    }

    public function performCreate(array $data): Model
    {
        return $this->invoiceService->create($data);
    }

    public function performUpdate(Model $record, array $data): Model
    {
        return $this->invoiceService->update($record, $data);
    }

    public function performDelete(Model $record): void
    {
        $this->invoiceService->delete($record);
    }
}
```

The service holds the logic and checks no permission, because the resource did.

### Telling the Person Something

Call `answer()` in one of the three methods when a write did more than save. The person reads the message once, and a
client finds it in its answer:

```php
$this->answer(__('The portal access was created.'), $record, lines: [
    ['label' => __('Password'), 'value' => $password, 'secret' => true],
]);
```

`lines` are shown once in a box.

## Validation

You write no form request. The rules come from the table and the form, and both hold on every channel:

```yaml
# app-configs/sales/details/customer-detail.yml
fields:
  - field: name
    label: Name
    type: text
    required: true
  - field: email
    label: Email
    type: email
    max: 100
  - field: customer_since
    label: Customer Since
    type: date
    default: today
  - field: custom_attributes.shelf
    label: Shelf
    type: text
```

- `required: true` holds for an API client as well. An update may leave the field out, but not empty it.
- A field no form shows is not written. The REST API, assistants and agents are told so with an error that names the fields
  of the form. Of a JSON column shown in part, such as `reminder.days`, the other keys stay as they are.
- `readOnly: true` refuses a changed value. The unchanged value may travel along, so a client can send back what it
  read.
- The field type brings its own rules: an `email` is an address, a `select` accepts one of its `options`.
- `min`, `max`, `pattern` and `format` narrow a value further, see [Field Types](field-types.md).
- A field hidden by `showIf` or `showIfNot` is never required.
- A unique index and a foreign key of the table need no rule. If a value exists already or names a record that does not, the
  error stands at the field. A record that others still use cannot be deleted.

A form can add rules, but not remove those of the table. When a module ships the YAML, the copy in your project counts.

A rule that compares fields or asks the database goes into `performCreate()` and `performUpdate()`:

```php
use Illuminate\Validation\ValidationException;

public function performCreate(array $data): Model
{
    if (filled($data['email'] ?? null) && Customer::where('email', $data['email'])->exists()) {
        throw ValidationException::withMessages(['email' => __('A customer with this e-mail address exists already.')]);
    }

    return parent::performCreate($data);
}
```

### Two People Change the Same Record

A record that is read carries a `version`. An update that sends the version back is refused with the status 409 when
somebody else changed the record in the meantime. The forms do this for you. An update without a version overwrites what
is stored.

The version is a fingerprint of the stored record. Send it back as you read it. A change of what the form stores in another
table, such as an address, counts too. The model needs its timestamps. A column in its `$hidden` does not count.

## Rules That Depend on Data

Some rules depend on the record: a paid invoice can no longer change, and a sent one keeps its total. `detailLayout()`
gets the form and returns it adapted:

```php
use App\Models\Invoice;
use Noerd\Helpers\LayoutFields;

public function detailLayout(array $layout, array $query, ?string $modelId): array
{
    $invoice = $modelId === null ? null : Invoice::find($modelId);

    if ($invoice?->status === 'paid') {
        $layout['readOnly'] = true;
    }

    if ($invoice?->status === 'sent') {
        $layout['fields'] = LayoutFields::map($layout['fields'], fn (array $field): array => ($field['field'] ?? null) === 'total'
            ? [...$field, 'readOnly' => true]
            : $field);
    }

    return $layout;
}
```

This holds on every channel. A locked field cannot be changed, and a locked form refuses to change or delete the record.
You can also drop a field, require it or replace its options. `LayoutFields::map()` visits every field, also those
inside a block. `$modelId` is `null` for a new record. Read nothing from `$query` but the [`scopes:`](list-view.md) of
the form: only the screen has a full address.

What only the screen draws, such as a notice or another title, belongs elsewhere: `screenLayout()` changes the form and
takes the same parameters, `listLayout()` changes the list:

```php
public function listLayout(array $config, array $query): array
{
    return isset($query['customer_id']) ? [...$config, 'description' => 'The invoices of one customer.'] : $config;
}
```

> **Warning:** A lock in `screenLayout()` protects nothing, because no other channel knows about it. Rules go into
> `detailLayout()`.

A page you wrote yourself gets further props from `listProps()` and `detailProps()`, see [Pages & Routes](pages.md).

## Related Records

Name a column of a related record by its relation, in a list, a form or the search:

```yaml
# app-configs/sales/lists/invoices-list.yml
searchableColumns:
  - number
  - customer.name
columns:
  - field: number
    label: Number
  - field: customer.name
    label: Customer
```

The relation is a method of the model that declares its return type and leads to one record: `BelongsTo`, `HasOne` or
`MorphOne`. The column is a field of the resource of that record.

```php
use Illuminate\Database\Eloquent\Relations\BelongsTo;

public function customer(): BelongsTo
{
    return $this->belongsTo(Customer::class);
}
```

The relation is loaded with the list. A person who may not read customers sees an empty value.

Relations your own code needs, for example in `currentValue()`, are loaded along by `eagerLoads()`:

```php
public function eagerLoads(): array
{
    return ['customer'];
}
```

A related column is read-only until the resource says how the related record is saved, see [Relation
Forms](relation-forms.md).

For a model without a resource, such as a log entry, name the columns that may be shown. The `name` of a user and of a
tenant needs no entry:

```php
protected function relatedColumns(): array
{
    return ['lastMail' => ['subject', 'sent_at']];
}
```

## Preventing Deletion

Whether a record may go is a matter of the model:

```php
class Customer extends Model
{
    use NoerdModel;

    public function deletionBlocker(): ?string
    {
        return $this->invoices()->exists() ? __('The customer has invoices.') : null;
    }
}
```

A reason refuses every `delete()`, also in a job or a seeder. The form then offers no delete, and a client gets the
reason.

Override `deletionBlocker(Model $record)` of the resource only for a reason that is true for this resource alone.
Another module adds its reason with an [extension](extending.md#extending-a-resource-of-another-module).

## Search and Filters

The list YAML says what the search looks in and which filters a list offers, for every channel. Where that is not
enough, the class helps: `filters` in `contract()` declares a filter of your own and `applyFilters()` applies it,
`searchWord()` and `applySearch()` change the search, and `order()` changes the sorting. [Search, Filters &
Sorting](list-filters.md) has an example of each.

## Several Resources for One Model

A second resource shows the same records in another way, for example the overdue invoices as a work list of their own:

```php
use Illuminate\Database\Eloquent\Builder;

class OverdueInvoiceResource extends InvoiceResource
{
    protected string|false|null $listYaml = 'sales::overdue-invoices-list';

    protected string|false|null $detailYaml = false;

    public static function ownsModel(): bool
    {
        return false;
    }

    public function newQuery(): Builder
    {
        return parent::newQuery()->where('status', '!=', 'paid')->whereDate('due_date', '<', today());
    }
}
```

`newQuery()` is the query behind every read of the resource. `ownsModel()` returns `false` in every resource but one, so
that it stays clear which resource answers for the model, for example when a relation leads to an invoice.

The second resource needs a route line of its own. As it has no form here, let the rows of its list open the form of the
invoice with [`openRecord:`](list-view.md).

When you only want other columns or filters, a [view of the list](list-view.md#multiple-list-views) is enough.

## Records Shared by Every Tenant

A model without a tenant is refused, so that nobody forgets one by accident. Say it when the records are shared on
purpose, or when `newQuery()` narrows them through their parent:

```php
class CountryResource extends ModelResource
{
    public static function model(): string
    {
        return Country::class;
    }

    public static function contract(): array
    {
        return ['tenantColumn' => null];
    }
}
```

### Bringing an Existing Table Along

A table that existed before noerd gets its `tenant_id` in three steps: add the column, fill it, require it.

```php
Schema::table('customers', fn (Blueprint $table) => $table->foreignId('tenant_id')->nullable()->constrained('noerd_tenants'));

DB::table('customers')->update(['tenant_id' => DB::table('noerd_tenants')->min('id')]);

Schema::table('customers', fn (Blueprint $table) => $table->unsignedBigInteger('tenant_id')->nullable(false)->change());
```

Rows without a `tenant_id` belong to nobody and are never shown.

## What a Client Reads

A client gets the fields of the form in the shape in which it sends them:

```json
{
    "id": 7,
    "number": "2026-0007",
    "customer_id": 3,
    "customer": { "name": "Ada GmbH" },
    "due_date": "2026-07-31",
    "total": 1190.5,
    "status": "sent",
    "version": "9f2c4be07a1d5836c0e4b7f3a92d6815"
}
```

Dates read as `YYYY-MM-DD`, points in time as ISO 8601 and enums by their value. A row of a list holds `id` and the
columns of the list. To hand a client a value the page should not draw, name the field or column with `show: false`.

A record also has a title, by which a picker or a link names it. It is the first text column of the list. Mark another
one with `recordTitle: true`.

## Naming a Resource in YAML

A YAML names another type of record by the key of its resource, never by a PHP class:

```yaml
# app-configs/sales/details/customer-detail.yml
relations:
  - label: Notes
    route: sales.notes.index
    arguments:
      subject_type: customer
      subject_id: $modelId
```

`Noerd\Resources\ResourceRegistry` translates the key for your code: `modelOf('customer')` returns the model class,
`morphOf('customer')` the value of a polymorphic type column, `keyOfModel(Customer::class)` the key and
`forModel(Customer::class)` the resource. Only `forModel()` also finds the resource of a parent class.

## Checking and Caching

`php artisan noerd:lint` checks every resource: the keys of `contract()`, the fields the screens name, references,
picklists and secrets.

`php artisan optimize` caches which resources exist together with the parsed YAML (`noerd:cache`), and `optimize:clear`
drops the cache (`noerd:clear`). While the cache exists, a changed YAML counts only once it is written again.

## Reference

### Keys of `contract()`

| Key | What it says |
|---|---|
| `internal`, `readOnly`, `createOnly`, `writeOnly`, `filterable` | Lists of columns, see [Adjusting Fields](#adjusting-fields) |
| `fields` | Every field declared by hand, or `false` for none |
| `operations` | What the resource offers: `list`, `get`, `create`, `update`, `delete`. All of them when left out. Without `create` and `update` every field is read-only |
| `filters` | Further list filters by name, written like a field |
| `sort` | The columns a list may be sorted by. When left out, all but JSON and long texts |
| `label`, `plural` | Other names than those taken from the model and the key |
| `about` | What the records are, instead of `about:` of the YAML |
| `hints` | A sentence for an assistant per operation: `'delete' => 'Refused while the customer has invoices.'` |
| `identifier` | What names a record besides its id, written like fields. `findRecord()` then looks it up. `[]` for a resource with a single record |
| `tenantColumn` | Only `null`, see [Records Shared by Every Tenant](#records-shared-by-every-tenant) |

What stands here wins over what noerd takes from the table and the screens. The lists of columns are added to it. An
unknown key is an error.

### Types and Rules of a Field

These are used in `fields`, `filters` and `identifier` of `contract()`.

| Type | Value |
|---|---|
| `string`, `integer`, `number`, `boolean` | A single value |
| `date`, `datetime` | `YYYY-MM-DD`, or a point in time in ISO 8601 |
| `enum` | One of `values` |
| `reference` | The id of a record of the resource named by `resource` |
| `list` | Rows, with their fields under `fields` |
| `map` | An array with free keys |
| `file` | An upload, narrowed by `accept` (a list of extensions), `maxSize` (kilobytes) and `multiple` |
| `mixed` | Any value |

| Key | Meaning |
|---|---|
| `required`, `nullable` | Must be filled, may be empty |
| `omittable` | May be left out, but not emptied |
| `requiredWithout` | Required while the named field is empty, or all of a list of fields |
| `min`, `max`, `size`, `between` | The length of a text, the value of a number, the number of rows |
| `format` | `email`, `url` or `uuid` |
| `pattern` | A regular expression with delimiters |
| `options` | The name of a picklist whose values are the only ones accepted |
| `rules` | Laravel validation rules for what the other keys cannot say |
| `readOnly`, `createOnly`, `writeOnly` | As in [Adjusting Fields](#adjusting-fields) |
| `sortable`, `filterable` | What a list may do with it |
| `description` | What the field means, for an assistant |

A field an [extension](extending.md#extending-a-resource-of-another-module) adds is written in PHP with the same words:
`Field::string('name')->required()`.

### Methods of the Class

| Method | When you override it |
|---|---|
| `static model()` | Always: the Eloquent model |
| `static contract()` | To adjust what the table and the screens say |
| `static ownsModel()` | To return `false` when another resource answers for the model |
| `performCreate($data)`, `performUpdate($record, $data)`, `performDelete($record)` | To do more than save, or to call a service |
| `defaults($given)` | For start values that depend on data |
| `reactions()` | To fill in fields while a form is edited |
| `currentValue($record, $field)` | To answer a computed value |
| `values($record)` | To change the whole record a client reads |
| `detailLayout($layout, $query, $modelId)` | For rules of the form that depend on data, on every channel |
| `screenLayout($layout, $query, $modelId)`, `listLayout($config, $query)` | For what only the screen draws |
| `detailProps($record, $query, $readOnly)`, `listProps($query)` | To pass further props to a page of your own |
| `eagerLoads()` | To load relations with every read |
| `relatedColumns()` | To show columns of a related model without a resource |
| `relationForms()` | To save a related record with the form |
| `newQuery()` | To narrow the records of the resource |
| `findRecord($identifier)` | To find a record by something else than its id |
| `applyFilters($query, $filters)` | To apply a filter of your own |
| `searchWord($query, $word, $columns, $filters)`, `applySearch($query, $search, $columns, $filters)` | To search values no column holds |
| `order($query, $sort, $direction)` | To sort in another way. The default is newest first |
| `deletionBlocker($record)` | For a reason against deleting that concerns this resource only |
| `objectPermitted($operation, $context)` | To ask another permission than that of the model, see [Permissions](permissions.md) |

## Next Steps

- [Using Resources in Code](using-resources.md): read and write records from PHP
- [Actions, Dialogs & Lookups](actions.md): steps beyond create, update and delete
- [List View](list-view.md) and [Detail View](detail-view.md): the two YAML files
