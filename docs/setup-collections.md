# Setup Collections

A setup collection is a small lookup table that every tenant maintains on its own: countries, units, lead sources. The
entries fill the dropdowns of your forms, and an administrator adds, renames or removes them in the setup.

You write one YAML file for it. There is no migration, no model and no route.

```yaml
# app-configs/setup/collections/units.yml
key: UNITS
title: Unit
listTitle: Units
fields:
  - field: name
    label: Name
    type: translatableText
    span: 8
    required: true
  - field: code
    label: Code
    type: text
    span: 4
    required: true
```

As soon as the file exists, administrators find **Units** in the setup under **Data Management**, with a list and a form
for its entries. noerd ships one collection, `COUNTRIES`, and fills it for every new tenant.

## Creating a Collection

Write the file by hand or let the command ask you for the titles and the fields:

```bash
php artisan noerd:make-collection units
```

The file name is in snake_case, and the key is the file name in capitals: `expense_categories.yml` has the key
`EXPENSE_CATEGORIES`. `noerd:lint` reports a key that differs.

The fields of a collection are written like those of a [form](detail-view.md): `label`, `span`, `required`, `min`, `max`
and the other rules work as usual. Each field is a column of the list and a field of the form, and its rules hold for
every entry, whoever saves it.

The command offers the types `text`, `textarea`, `translatableText`, `translatableTextarea`, `translatableRichText`,
`image`, `email`, `phone`, `checkbox`, `select`, `date`, `datetime` and `number`. By hand you may use every
[field type](field-types.md). A translatable field holds one text per language, see
[Translatable Fields](languages.md#translatable-fields).

A setup collection suits a list of names and codes. As soon as records have relations, permissions or logic of their own,
write a [resource](resources.md).

## Using a Collection in a Form

The field type `setupCollectionSelect` shows the entries as a dropdown:

```yaml
# app-configs/sales/details/customer-detail.yml
- field: country_code
  label: Country
  type: setupCollectionSelect
  options:
    collection: COUNTRIES
    label: name
    value: code
  span: 6
```

| Key of `options` | What it does |
|---|---|
| `collection` | The key of the collection, in capitals |
| `label` | The field of an entry that is shown, `name` when left out |
| `value` | The field of an entry that is stored; without it, the id of the entry |

Name a `value`, such as a code. A stored code still means something when the entry is deleted later, and nothing keeps an
administrator from deleting an entry that is in use. A stored id does not.

The form accepts only a value of the collection, on the screen as over REST and MCP. A collection without entries accepts
any value.

## Reading Entries in PHP

`selectOptions()` returns the entries of the current tenant as options, with the labels in the selected language:

```php
use Noerd\Services\SetupCollectionService;

$countries = SetupCollectionService::selectOptions('COUNTRIES', 'name', 'code');
// [['value' => 'DE', 'label' => 'Germany'], …]
```

For the other fields of an entry, read the models. The values stand in the column `data`:

```php
use Noerd\Models\NoerdCollection;

$units = NoerdCollection::firstWhere('collection_key', 'UNITS')?->entries ?? collect();

foreach ($units as $unit) {
    $unit->data['code'];
    $unit->data['name']['en'];
}
```

`SetupCollectionService::getCollectionFields('units')` returns the definition, with its titles and fields. It takes the
file name, not the key.

## Creating Entries in PHP

A module can fill its collection when a tenant gets the app:

```php
use Noerd\Models\NoerdCollection;

$units = NoerdCollection::firstOrCreate(['collection_key' => 'UNITS'], ['name' => 'Units']);

if ($units->entries()->doesntExist()) {
    $units->entries()->create([
        'data' => ['name' => ['en' => 'Hour', 'de' => 'Stunde'], 'code' => 'h'],
        'sort' => 0,
    ]);
}
```

Both models belong to a tenant. Outside a request, enter it first with
[`TenantContextService::run()`](tenants.md).

## Where Definitions and Entries Live

The definition is a file of your project. It is committed, deployed and the same for every tenant. The folder is
`app-configs/setup/collections`; the config key `noerd.collections.setup_yaml_path` names another one. A module ships its
collections in the same folder of its own `app-configs/`, and its install command copies them into the project.

The entries are data of a tenant. They are stored in `noerd_collections` (one row per tenant and collection) and
`noerd_collection_entries` (one row per entry, with `data` and `sort_order`).

## The Setup Screens

The list shows a column per field and is ordered by **Sort Order**. Its search looks into every text, in all languages.
While the tenant has several active [languages](languages.md), a language filter above the list and a switch in the form
choose which translation you see and edit.

Only administrators open these screens. An assistant that works for an administrator reaches the entries over
[MCP](mcp.md) as `noerd_collection_entry`: `list_noerd_collection_entries` with the filter `collection: units`,
`create_noerd_collection_entry` and so on.

## YAML Keys

| Key | What it does |
|---|---|
| `key` | The file name in capitals, required |
| `title` | What one entry is called: the title of the form |
| `listTitle` | The title of the list and of the navigation entry; the file name when left out |
| `description` | What the entries are for |
| `fields` | The fields of an entry, required |
