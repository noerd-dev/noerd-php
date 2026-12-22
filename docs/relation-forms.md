# Relation Forms

A relation form edits a related record inside the form of its owner. A customer has a billing address in a table of its
own, and a person fills in both on one page and saves once.

You need two things: the fields in the form, named by the relation, and one entry in the [resource](resources.md) that
says the related record may be saved.

```yaml
# app-configs/sales/details/customer-detail.yml
fields:
  - field: name
    label: Name
    type: text
    span: 12
  - type: block
    title: Billing Address
    span: 12
    fields:
      - field: billingAddress.street
        label: Street
        type: text
        span: 12
      - field: billingAddress.postal_code
        label: Postal Code
        type: text
        span: 4
      - field: billingAddress.city
        label: City
        type: text
        span: 8
```

```php
use App\Models\Customer;
use Noerd\Data\RelationFormDefinition;
use Noerd\Resources\ModelResource;

class CustomerResource extends ModelResource
{
    public static function model(): string
    {
        return Customer::class;
    }

    public function relationForms(): array
    {
        return [
            'billingAddress' => RelationFormDefinition::make('billingAddress'),
        ];
    }
}
```

That is all. The form shows the stored address, and a save creates or changes it together with the customer. A client
writes it in the same way, as `{"billingAddress": {"city": "Berlin"}}`.

## The Relation

`billingAddress` is a relation of the model. The method declares its return type, which is `BelongsTo`, `HasOne` or
`MorphOne`:

```php
use Illuminate\Database\Eloquent\Relations\HasOne;

public function billingAddress(): HasOne
{
    return $this->hasOne(CustomerAddress::class);
}
```

The columns are fields of the resource of the related model. If that model has no resource, name the columns in
`relatedColumns()`, see [Related Records](resources.md#related-records).

Without the entry in `relationForms()` the columns can be shown, but not changed. With it, a column can be written while
the form shows it and does not mark it `readOnly`. To limit the columns whatever the form shows, name them:

```php
RelationFormDefinition::make('billingAddress', ['street', 'postal_code', 'city']);
```

## How the Related Record Is Saved

The owner is saved first, then the related record, in one database transaction. If one of them fails, nothing is stored.

An existing related record is changed. If there is none, it is created and linked to the owner. An empty text is stored
as `null`.

The related record is saved only when at least one of its fields is filled, so a person can leave the whole address
empty.

> **Note:** Clearing every field of a stored address therefore changes nothing. Add `->persistWhen(fn (): bool => true)`
> when it should empty the record.

### Saving It Yourself

Hand the data to a service when saving follows rules of its own:

```php
use Noerd\Data\RelationFormDefinition;

public function __construct(private readonly CustomerAddressService $customerAddressService) {}

public function relationForms(): array
{
    return [
        'billingAddress' => RelationFormDefinition::make('billingAddress')
            ->persistWhen(fn (array $data): bool => filled($data['street'] ?? null))
            ->persistUsing(function (Customer $customer, array $data): void {
                $this->customerAddressService->saveBillingAddress($customer, $data);
            }),
    ];
}
```

`persistWhen()` decides whether the data is worth saving. `persistUsing()` replaces the saving. `$data` holds the
validated columns by their plain names (`street`, not `billingAddress.street`), and `$customer` is stored already.

## Validation

The rules of the related table and those of your form hold, as for every other field (see
[Validation](resources.md#validation)). A new related record also needs every column its table requires, unless you save
it with `persistUsing()`.

Add rules with `validateUsing()`, again by the plain column name. They count only when the related record is saved:

```php
RelationFormDefinition::make('billingAddress')->validateUsing(
    ['postal_code' => ['required', 'digits:5']],
    ['postal_code.digits' => __('A postal code has five digits.')],
);
```

A message appears at its field. Its key is the name in the form: `billingAddress.postal_code`.

## Permissions

A person needs the permission to create or change the related records as well. Without it the whole save is refused with
a 403. A person who may not read them sees empty fields.

## Testing

Send the related columns with the owner:

```php
it('saves the billing address with the customer', function (): void {
    actingAsNoerdUserForApp('SALES');

    $this->post(route('sales.customers.store'), ['record' => [
        'name' => 'Ada GmbH',
        'billingAddress' => ['street' => 'Main Street 1', 'postal_code' => '10115', 'city' => 'Berlin'],
    ]])->assertRedirect();

    expect(Customer::sole()->billingAddress->city)->toBe('Berlin');
});
```

[Testing](testing.md) shows how to write such a test without depending on the YAML of your project.

To pick an existing record instead of editing it, use a [relation field](custom-fields.md#relation-fields).
