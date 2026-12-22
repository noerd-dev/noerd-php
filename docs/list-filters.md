# Search, Filters & Sorting

A list with thousands of records is only useful when people find the right ones. Every list therefore has a search field, a
filter on each column and a sort order. You add dropdowns for the questions people ask most, such as "only open invoices".

Everything combines: a record has to match the search and all filters. The [REST API](rest-api.md) and
[assistants](mcp.md) search and filter by the same rules as the page.

```yaml
# app-configs/sales/lists/customers-list.yml
searchableColumns:
  - name
  - email
  - city
defaultSort:
  field: name
  direction: asc
filters:
  - field: status
    label: Status
    options:
      - value: active
        label: Active
      - value: archived
        label: Archived
columns:
  - field: name
    label: Name
  - field: city
    label: City
  - field: status
    label: Status
```

## Search

The search looks in the fields you name in `searchableColumns:`. These can be columns of the table, keys of
`custom_attributes` and columns of a related record:

```yaml
# app-configs/sales/lists/invoices-list.yml
searchableColumns:
  - number
  - customer.name
  - custom_attributes.cost_center
```

If you leave the key out, the search looks in all text columns of the table and in the text columns of related records the
list shows.

Every word a person types has to appear somewhere in these fields, in any order. "Lovelace London" finds the customer named
Ada Lovelace in the city of London.

The key `s` leads into the search field, and `disableSearch: true` removes the field. Each
[view of a list](list-view.md#multiple-list-views) has a search of its own.

> **Note:** The search finds a word anywhere in a text, so an ordinary database index does not speed it up. On large tables,
> name only the columns people really search for.

### A Search of Its Own

Some values are not stored in a column the search can read. Override `searchWord()` in the resource class and add your
condition. It is called once for each word:

```php
use Illuminate\Database\Eloquent\Builder;

protected function searchWord(Builder $query, string $word, array $columns, array $filters): void
{
    $this->searchColumnsMatch($query, $word, $columns);

    $query->orWhereHas('contacts', fn (Builder $contacts) => $contacts->where('name', 'like', "%{$word}%"));
}
```

`searchColumnsMatch()` searches the fields of the YAML as usual.

A phone number has spaces, but is one value. For such a case override `applySearch()`, which gets the whole text:

```php
public function applySearch(Builder $query, string $search, array $columns, array $filters = []): void
{
    $digits = ltrim((string) preg_replace('/\D+/', '', $search), '0');

    $query->where(function (Builder $either) use ($search, $columns, $filters, $digits): void {
        $either->where(fn (Builder $words) => parent::applySearch($words, $search, $columns, $filters));

        if (mb_strlen($digits) >= 4) {
            $either->orWhere('phone_digits', 'like', "%{$digits}%");
        }
    });
}
```

With a column `phone_digits` that holds only the digits, "0911 123456" now finds "+49 911 123456".

## Column Filters

Every column stored in the table has a funnel in its heading. You configure nothing for it. What it offers depends on the
column:

| Column | The filter offers |
|---|---|
| `bool`, `boolCheck` | Yes or no |
| With `options:` | The options, empty and not empty |
| All others | An input, and buttons for empty and not empty |

In the input people type a value or a comparison:

| Input | Finds |
|---|---|
| `lon` | Texts that contain "lon" |
| `=London` | Exactly this text |
| `250` | Exactly this number |
| `>1,000.50` | Larger numbers. `>=`, `<` and `<=` work too |
| `2026-07-17` | This day |
| `>=2026-01-01` | This day and all later ones |
| `!=5` or `<>5` | Everything but this value, records without a value included |
| `=` | Empty values |
| `!=` or `<>` | Values that are not empty |

Numbers and dates are read in the notation of the person, so `>1.000,50` and `17.07.2026` work with German formats. A yes/no
column takes `1` or `true` and `0` or `false`. An input that makes no sense, such as a word on a number column, filters
nothing, and the filter says so. The REST API, assistants and agents get an error instead.

An active filter appears as a chip above the rows and can be removed there. With more than one filter, "Clear all filters"
removes them at once.

Columns of a related record, computed values and lists in the tab of a form have no funnel.

## Header Filters

A header filter is a dropdown above the rows. It suits the few questions people ask every day:

```yaml
filters:
  - field: status
    label: Status
    options:
      - value: open
        label: Open
      - value: paid
        label: Paid
    default: open
  - field: customer_id
    label: Customer
    type: resource
    resource: customer
  - field: due_date
    label: Year
    type: years
```

`field` is a field of the resource. It does not have to be a column of the list. The `type` says what the dropdown offers:

| `type` | The dropdown offers |
|---|---|
| `picklist` (default) | The choices under `options:` |
| `resource` | The records of another resource, by their title |
| `years` | The years that occur in the date column, newest first |
| `dateFrom` | A day or period. The list shows the records from then on |
| `dateUntil` | A day or period. The list shows the records up to then, that day included |

With `default:` the list opens with this choice. People can still clear it.

A dropdown with many choices can be searched by typing. One without any choices is left out, and so is one for the
[parent record](list-view.md#lists-of-one-parent-record) of the list, because there is nothing to choose.

### Date Filters

`dateFrom` and `dateUntil` offer periods such as "This Month", and a date of the person's choice:

```yaml
filters:
  - field: customer_since
    label: Customer since
    type: dateFrom
    default: this_year
```

`dateFrom` starts with the first day of a period, `dateUntil` ends with its last day. "Last Month" in the filter above shows
everybody who became a customer since the first day of last month; a `dateUntil` filter would show everybody up to its last
day. As a `default` you can use `today`, `this_week`, `this_month`, `last_month`, `this_quarter`, `last_quarter` and
`this_year`, or a date.

A list has one filter per field. For a range with a start and an end you need two
[filters of your own](#filters-that-need-php).

### Choices That Need PHP

If the choices come from your code, register them as a [picklist](custom-fields.md#picklists) and name it:

```yaml
filters:
  - field: owner_id
    label: Owner
    options:
      picklist: tenantUsers
```

`tenantUsers` ships with noerd and lists the people of the tenant. In a list of one parent record, your picklist gets the
parent as its second argument, for example `['customer_id' => 5]`, and can offer only what fits.

### Filters That Need PHP

A header filter compares a field with the chosen value. For any other question, declare a filter in the resource class and
apply it yourself. Two filters for a range of due dates look like this:

```php
use Illuminate\Database\Eloquent\Builder;

public static function contract(): array
{
    return [
        'filters' => [
            'due_from' => ['type' => 'date', 'nullable' => true],
            'due_until' => ['type' => 'date', 'nullable' => true],
        ],
    ];
}

public function applyFilters(Builder $query, array $filters): void
{
    parent::applyFilters($query, array_diff_key($filters, ['due_from' => true, 'due_until' => true]));

    $query
        ->when($filters['due_from'] ?? null, fn (Builder $query, string $day) => $query->whereDate('due_date', '>=', $day))
        ->when($filters['due_until'] ?? null, fn (Builder $query, string $day) => $query->whereDate('due_date', '<=', $day));
}
```

```yaml
# app-configs/sales/lists/invoices-list.yml
filters:
  - field: due_from
    label: Due from
    type: dateFrom
  - field: due_until
    label: Due until
    type: dateUntil
```

Hand all other filters to the parent method, but not your own, because the table has no such column. A `description` in the
declaration tells an assistant what the filter means.

### Filter Properties

| Key | Description |
|---|---|
| `field` | The field to filter by. Required |
| `label` | The text of the dropdown |
| `type` | `picklist` (default), `resource`, `years`, `dateFrom` or `dateUntil` |
| `options` | For `picklist`: rows with `value` and `label`, `picklist:` with a name, or `collection:` with the key of a setup collection |
| `resource` | For `resource`: the key of the resource |
| `default` | The choice the list opens with |

## Sorting

A click on a heading sorts by that column, a second click turns the order around. This works for every column of the table
except JSON and long texts. To allow only some of them, name them in the resource class:

```php
public static function contract(): array
{
    return [
        'sort' => ['name', 'city', 'customer_since'],
    ];
}
```

`defaultSort:` in the YAML says how the list starts:

```yaml
defaultSort:
  field: revenue
  direction: desc
```

Without a `direction` the order is descending. Without `defaultSort:` the newest record comes first.

If a column cannot be sorted by its plain value, override `order()` in the resource class:

```php
use Illuminate\Database\Eloquent\Builder;

public function order(Builder $query, ?string $sort = null, string $direction = 'asc'): void
{
    if ($sort === 'status') {
        $query->orderByRaw("CASE status WHEN 'overdue' THEN 0 WHEN 'open' THEN 1 ELSE 2 END " . ($direction === 'desc' ? 'DESC' : 'ASC'));
    }

    parent::order($query, $sort === 'status' ? 'due_date' : $sort, $direction);
}
```

## The State of a List

What a person searched, filtered and sorted stands in the address of the list. They can reload the page, bookmark it or send
the link to a colleague:

```
/sales/customers?search=london&filter[status]=active&sort=revenue&direction=desc
```

| Parameter | Description |
|---|---|
| `search` | The text of the search |
| `filter[{field}]` | The choice of a header filter |
| `cf[{field}]` | The input of a column filter, for example `cf[revenue]=>1000` |
| `sort`, `direction` | The column and `asc` or `desc` |
| `page`, `per_page` | The page, and the number of records on it: 10, 25, 50 (default), 100 or 200 |
| `view` | The [view](list-view.md#multiple-list-views) of the list |

`noerd.resources.channels.screen.max_per_page` in `config/noerd.php` limits the records per page.

You can link to a filtered list from your own code in the same way:

```php
route('sales.invoices.index', ['filter' => ['status' => 'open']]);
```

noerd also remembers the state for the person. When they come back to the list from the navigation, its sorting, filters,
view and number of records per page are as they left them. The search starts empty. After signing out everything is back to
the start.

A link that names a part of the state itself is shown exactly as it is. The state is also not kept for lists in a modal or in
the tab of a form, nor for the list of one parent record.
