# Relation & Custom Fields

noerd brings [field types](field-types.md) for texts, numbers, dates, choices and files. This page shows the three you
register yourself: a **relation field** that picks a record of another resource, a **field type of your own** that you
draw in React, and a **picklist**, a list of options that comes from PHP.

All three are registered in a service provider. The examples use the `AppServiceProvider` of a project. A
[module](creating-modules.md) registers the same definitions through a method of its own provider, which each section
names.

## Relation Fields

An invoice belongs to a customer and holds the `customer_id`. A relation field shows the name of the customer instead of
the number, opens the list of customers to pick one, and opens the customer when you click on the name.

Register a type for the customer once:

```php
use App\Models\Customer;
use Noerd\Data\RelationFieldDefinition;
use Noerd\Services\RelationFieldRegistryService;

public function boot(): void
{
    app(RelationFieldRegistryService::class)->register('customerRelation', RelationFieldDefinition::model(
        listRoute: 'sales.customers.index',
        detailRoute: 'sales.customers.edit',
        modelClass: Customer::class,
    ));
}
```

Then use it in every form that has a customer:

```yaml
# app-configs/sales/details/invoice-detail.yml
fields:
  - field: customer_id
    label: Customer
    type: customerRelation
    span: 6
```

Name the type after the column: `customer_id` becomes `customerRelation`. `noerd:make-resource` then writes this field
for the column by itself, and a list can show the name with [`type: relationBadge`](list-view.md#column-types).

The field shows the title the resource gives its records, which is the first text column of its list. When the form is
saved, the server checks that the chosen record exists in the tenant.

In a module, return the definitions from `relationFields()` of the service provider:

```php
protected function relationFields(): array
{
    return [
        'customerRelation' => RelationFieldDefinition::model(
            listRoute: 'sales.customers.index',
            detailRoute: 'sales.customers.edit',
            modelClass: Customer::class,
        ),
    ];
}
```

The examples below show only the definition, under the name of its type.

### Showing Another Title

Give the field a title of its own with `titleResolver`, the name of a column or a closure:

```php
use Noerd\Helpers\CurrencyHelper;

'invoiceRelation' => RelationFieldDefinition::model(
    listRoute: 'sales.invoices.index',
    detailRoute: 'sales.invoices.edit',
    modelClass: Invoice::class,
    titleResolver: fn (Invoice $invoice): string => $invoice->number . ' (' . CurrencyHelper::format((float) $invoice->total) . ')',
),
```

### Narrowing the List

The contact of an invoice should be one of its customer. `scope` hands a field of the form to the list, here
`customer_id` of the invoice as the parameter `customer_id`:

```php
'contactRelation' => RelationFieldDefinition::model(
    listRoute: 'sales.contacts.index',
    detailRoute: 'sales.contacts.edit',
    modelClass: Contact::class,
    scope: ['customer_id' => 'customer_id'],
),
```

The list names the parameter in its `scopes:`, see [Scoped Forms](detail-view.md#scoped-forms). As long as the invoice
has no customer, there is nothing to pick from.

`filters` narrow the list without this condition. Each is a fixed value or `$` and a field, and is left out while the
field is empty: `filters: ['status' => 'active', 'except_id' => '$id']`.

> **Note:** Both read the saved record. After choosing another customer, save the form before you pick a contact.

`scope` and `filters` only decide what is offered. If a contact of another customer must be refused, check it in
[`performCreate()` and `performUpdate()`](resources.md#validation) of the resource.

### Records of Several Types

A task may be about a customer or an invoice. Register a type that offers both relations:

```php
app(RelationFieldRegistryService::class)->registerPolymorphic(
    'subjectRelation',
    ['customerRelation', 'invoiceRelation'],
    storesModelClass: true,
);
```

In the form, `typeField:` names the column that holds the type:

```yaml
- field: subject_id
  typeField: subject_type
  label: Subject
  type: subjectRelation
  span: 6
```

The person chooses the type first and then the record. With `storesModelClass: true` the column holds what `morphTo()`
of Eloquent expects. Without it, the column holds the name of the relation type, such as `customerRelation`. A type that
is not registered, for example because its module is not installed, is not offered.

### Drawing the Relation Yourself

A relation can look different, for example a customer as a card with city and phone number. Name an element of your own
and the fields it needs besides the title:

```php
'customerCardRelation' => RelationFieldDefinition::model(
    listRoute: 'sales.customers.index',
    detailRoute: 'sales.customers.edit',
    modelClass: Customer::class,
    element: 'noerd::customer-card',
    recordFields: ['city', 'phone'],
),
```

The element is a React component. [Custom Field Types](#custom-field-types) explains where its file lies.
`useRelationField()` brings the behavior, so you only write the markup:

```tsx
// resources/js/noerd/fields/themes/default/customer-card.tsx
import Button from '@noerd/react/components/ui/Button'
import InputError from '@noerd/react/components/ui/InputError'
import InputLabel from '@noerd/react/components/ui/InputLabel'
import { useRelationField } from '@noerd/react/hooks'
import { __, type FieldProps } from '@noerd/react/runtime'

export default function CustomerCard(props: FieldProps) {
    const { related, label, control, error, state, openPicker, openDetail, clear } = useRelationField(props)

    return (
        <div>
            {label && <InputLabel htmlFor={control.id} value={label} required={state.required} />}
            {related && (
                <p className="text-sm">
                    {related.title}, {String(related.record?.city ?? '')}
                </p>
            )}
            {related && <Button variant="ghost" onClick={openDetail}>{__('Open')}</Button>}
            {!state.readonly && (
                <Button id={control.id} variant="secondary" onClick={openPicker}>
                    {__('Select')}
                </Button>
            )}
            {related && !state.readonly && <Button variant="ghost" onClick={clear}>{__('Remove')}</Button>}
            <InputError {...error} className="mt-2" />
        </div>
    )
}
```

| `useRelationField()` | Description |
|---|---|
| `related` | The chosen record with `id`, `title` and `record` (the `recordFields`), or `null` |
| `hasValue`, `displayTitle` | Whether a record is chosen, and its title |
| `openPicker()`, `openDetail()`, `clear()` | Opens the list, opens the record, empties the field |
| `state.required`, `state.readonly`, `state.helpText` | What the YAML says. `state.readonly` is also true while there is no list to pick from |
| `inputProps` | The attributes of an input that shows the title and opens the list or the record |
| `label`, `control`, `error` | As in [`useField()`](#custom-field-types) |

### All Parameters

| `RelationFieldDefinition::model()` | Description |
|---|---|
| `listRoute` | The list to pick from. Required |
| `detailRoute` | The form a click on the title opens |
| `modelClass` | The model of the related record. Without it, the field has no title and the id is not checked |
| `titleResolver` | Another title: a column or a closure that gets the record |
| `scope` | Parameters of the list, read from fields of the record. The list opens only when all of them have a value |
| `filters` | Parameters of the list that may be missing |
| `element` | The element that draws the field |
| `recordFields` | Fields of the related record the element gets |

## Custom Field Types

If no type fits, write your own. It has two parts: a name you register in PHP and an element, the React component that
draws the field. This example rates a customer with a slider.

Register the type in a service provider:

```php
use Noerd\Data\FieldTypeDefinition;
use Noerd\Services\FieldTypeRegistryService;

public function boot(): void
{
    app(FieldTypeRegistryService::class)->register('rating', FieldTypeDefinition::element('noerd::rating'));
}
```

Write the element. Its file name is the second half of `noerd::rating`:

```tsx
// resources/js/noerd/fields/themes/default/rating.tsx
import InputError from '@noerd/react/components/ui/InputError'
import InputLabel from '@noerd/react/components/ui/InputLabel'
import { useField } from '@noerd/react/hooks'
import { __, type FieldProps } from '@noerd/react/runtime'

export default function Rating(props: FieldProps) {
    const { model, setModel, label, required, readonly, control, error } = useField(props)

    return (
        <div>
            {label && <InputLabel htmlFor={control.id} value={__(label)} required={required} />}
            <input
                {...control}
                type="range"
                min={0}
                max={Number(props.field.max ?? 10)}
                value={Number(model ?? 0)}
                disabled={readonly}
                onChange={(event) => setModel(event.target.valueAsNumber)}
            />
            <InputError {...error} className="mt-2" />
        </div>
    )
}
```

And use it:

```yaml
- field: rating
  label: Rating
  type: rating
  max: 5
  span: 6
```

After `npm run build` the slider stands in the form. noerd finds every file in
`resources/js/noerd/fields/themes/default/` by its name, so there is nothing else to register. If your installation uses
another [theme](themes.md), that theme may draw the label itself. `label` is empty then, which is why the example checks
it.

`props.field` holds the keys of the YAML, and `useField()` connects the element to the form:

| `useField()` | Description |
|---|---|
| `model`, `setModel(value)` | Reads and writes the value |
| `label`, `placeholder` | The texts of the YAML, not translated yet: `__(label)` |
| `required`, `readonly` | Whether the field must be filled, and whether it is locked |
| `control` | Attributes for the input, such as its `id`. They connect it with the label and the messages |
| `error` | The attributes of `<InputError>` |
| `form` | The whole form, see [Adjusting the Page](detail-view.md#adjusting-the-page) |

Build the element from the [UI parts](ui-parts.md) of noerd where you can, such as `InputControl`, `ChoiceControl` or
`Toggle`. They match the other fields and can be used with the keyboard. If you put a button next to the input, give it
`tabIndex={useBesideTabIndex()}` from `@noerd/react/hooks`, so that the Tab key moves on to the next field.

### In a Module

A module returns its types from `fieldTypes()` and uses its own key instead of `noerd`:

```php
protected function fieldTypes(): array
{
    return ['rating' => FieldTypeDefinition::element('sales::rating')];
}
```

The file is `resources/js/fields/rating.tsx` of the module. Its `resources/js/noerd-module.ts` registers the folder:

```ts
import type { NoerdModuleApi } from '@noerd/react/runtime'

export default function registerSales(api: NoerdModuleApi): void {
    api.fields.registerGlob(import.meta.glob('./fields/**/*.tsx'), { prefix: 'sales' })
}
```

A file in `fields/themes/compact/rating.tsx` draws the field differently in the theme `compact`.

### Data From the Server

Hand data to the element with a second argument, a closure. It gets the YAML field, the values of the record and its id,
and what it returns arrives as `props.extra`:

```php
FieldTypeDefinition::element('noerd::rating', fn (array $field, array $record, int|string|null $modelId): array => [
    'average' => Customer::query()->avg('rating'),
])
```

```tsx
<p>{__('Average')}: {String(props.extra?.average ?? '–')}</p>
```

### Checking the Value

The value is checked against its column, and `required`, `min`, `max`, `pattern` and `format` of the YAML work as
always. Add Laravel rules with `validates()`. They run on every channel:

```php
use Illuminate\Validation\Rule;

FieldTypeDefinition::element('noerd::warehouse')
    ->validates(fn (array $field, mixed $stored, array $record): array => ['integer', Rule::in(app(WarehouseService::class)->openIds())])
```

The closure gets the YAML field, the stored value and the stored record, which is an empty array for a new one.

### Keys of Your Own

If your type reads a YAML key noerd does not know, declare it. `noerd:lint` and the schema of your editor then accept
it:

```php
use Noerd\Services\YamlSchemaService;

app(YamlSchemaService::class)->extend('field', [
    'warehouseGroup' => ['type' => 'string', 'description' => 'The group of warehouses to choose from.'],
]);
```

A module returns the same from `yamlKeys()`: `return ['field' => ['warehouseGroup' => [...]]];`.

### A Value No Column Holds

Sometimes a field has no column, such as the recipients of a message that is sent when it is created. Without a column
noerd does not know what the field may write, so it is read-only. Say it with `binds()`:

```php
FieldTypeDefinition::element('noerd::recipients')->binds([
    'type' => 'map',
    'nullable' => true,
    'writeOnly' => true,
    'createOnly' => true,
])
```

The words are those of a [field in `contract()`](resources.md#types-and-rules-of-a-field). A closure works as well and
gets the YAML field. The value then reaches `performCreate()` and `performUpdate()` of your resource, where you do with
it what is needed:

```php
public function performCreate(array $data): Model
{
    $message = parent::performCreate(Arr::except($data, 'recipients'));
    $this->messageService->send($message, $data['recipients'] ?? []);

    return $message;
}
```

### A Field Without a Value

A type that only shows something, such as a preview, has no value at all. Mark it with `unbound()`, and its YAML needs
no `field:`:

```php
FieldTypeDefinition::element('noerd::invoice-preview')->unbound()
```

## Picklists

A picklist is a named list of options from PHP. Register it once and use it in any form or list:

```php
use App\Models\Warehouse;
use Noerd\Services\PicklistRegistryService;

public function boot(): void
{
    app(PicklistRegistryService::class)->register('warehouses', fn (?string $search = null, array $scope = []): array => Warehouse::query()
        ->when($search, fn ($query) => $query->where('name', 'like', "%{$search}%"))
        ->orderBy('name')
        ->pluck('name', 'id')
        ->all());
}
```

```yaml
- field: warehouse_id
  label: Warehouse
  type: select
  options:
    picklist: warehouses
```

Return an array of value and label, or a list of rows with `value` and `label`. The query runs in the tenant of the
person, so you need no condition for it. A form calls the closure without arguments. A list filter and a client that
searches the options pass a search text and the parent record of the list, for example `['customer_id' => 5]`. You can
ignore both.

The same name works in three more places:

- as a [header filter](list-filters.md#header-filters) of a list,
- in the columns of a [position table](detail-view.md#position-tables),
- as the `options` of a [field in `contract()`](resources.md#declaring-the-fields-by-hand).

A module returns its picklists from `picklists()` of the service provider, as an array of name and closure. Another
module can use them by name without depending on it.

noerd brings a few itself: `tenantUsers` (the people of the tenant), `currencies`, `formatLocales` (the notations of
numbers and dates) and `noerdActiveLanguages` (the languages of the tenant).

`noerd:lint` reports a picklist that is not registered.
