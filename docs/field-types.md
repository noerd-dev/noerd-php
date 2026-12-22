# Field Types

This page lists every type a field can have and the options that go with it. Fields stand under `fields:` in the YAML of
a [form](detail-view.md), a [dialog](actions.md#actions-and-dialogs) and a [settings page](settings-page.md), and work
the same in all three:

```yaml
fields:
  - field: name
    label: Name
    type: text
    span: 6
    required: true
  - field: status
    label: Status
    type: select
    span: 6
    options:
      - value: active
        label: Active
      - value: blocked
        label: Blocked
```

## All Types

| Type | What it is |
|---|---|
| [`text`](#text-number-date-and-time) | A line of text |
| [`number`](#text-number-date-and-time) | A number |
| [`date`, `datetime`, `time`](#text-number-date-and-time) | A date, a date with time, a time |
| [`url`, `password`, `color`, …](#text-number-date-and-time) | Any other input type of HTML |
| [`textarea`](#textarea) | Text over several lines |
| [`email`](#email-and-phone) | An e-mail address with a link to write to it |
| [`phone`](#email-and-phone) | A phone number with a link to call it |
| [`currency`](#currency) | An amount of money |
| [`checkbox`](#checkbox) | Yes or no |
| [`select`](#select) | One of several options |
| [`setupCollectionSelect`](#setupcollectionselect) | One entry of a setup collection |
| [`belongsToMany`](#belongstomany) | Several options |
| [`customerRelation`, …](#relation-fields) | A related record |
| [`pickMany`](#pickmany) | Several records of another resource |
| [`image`](#image) | An uploaded image |
| [`file`, `dropzone`](#file-and-dropzone) | Uploaded files |
| [`mediaFile`](#mediafile) | A file of the media library |
| [`richText`](#richtext) | Formatted text |
| [`translatableText`, `translatableTextarea`, `translatableRichText`](#translatable-fields) | A text in several languages |
| [`languageSwitch`](#translatable-fields) | The buttons that switch the language of translatable fields |
| [`block`](#block) | A group of fields |
| [`spacer`](#spacer) | An empty space |
| [`notice`](#notice) | A text that explains something |
| [`lookup`](#lookup) | A computed value to read |
| [`map`](#map) | Structured data that only a client without a screen sends |

Modules bring further types, and you can [write your own](custom-fields.md#custom-field-types). A type nobody registered
is drawn as a plain input; `php artisan noerd:lint` reports it.

## Common Options

These work with every type that holds a value:

| Option | Default | Description |
|---|---|---|
| `field` | | The field of the record: a column (`email`), a key of `custom_attributes` (`custom_attributes.region`) or a column of a related record (`billingAddress.city`). Required |
| `label` | | The label, a translation key |
| `type` | `text` | One of the types above |
| `span` | `3` | The width in columns of the twelve-column grid. A `block` takes `12` |
| `tab` | `1` | The number of the [tab](detail-view.md#tabs) the field stands on |
| `required` | `false` | The field must be filled, see [Validation](#validation) |
| `readOnly` | `false` | Shows the value, but nobody can change it, on any channel |
| `default` | | The value a new record starts with, see [Default Values](#default-values) |
| `placeholder` | | A hint in the empty input, or the text of the empty option of a choice |
| `helpText` | | An explanation behind a question mark next to the label |
| `min`, `max`, `pattern`, `format` | | Limits of the value, see [Validation](#validation) |
| `showIf`, `showIfNot` | | Shows or hides the field, see [Conditional Display](#conditional-display) |
| `show` | `true` | `false` keeps the field in the form without drawing it. It is loaded, and a client or your own page can write it |
| `quickCreate` | `false` | Also shows the field in the [short form](detail-view.md#quick-create) of a new record |
| `description` | | An explanation for clients without a screen, such as an MCP assistant |
| `highlight` | `false` | Tints the field to point out a proposed value. Usually [set in PHP](detail-view.md#rules-that-depend-on-the-data) |
| `number` | counted | The number of the row in the `numbered` [theme](themes.md) |

## Text and Numbers

### Text, Number, Date and Time

These are the inputs your browser brings: `text`, `number`, `date`, `time`, `url`, `password`, `color` and the other
input types of HTML. `datetime` is the browser's input for a date with time. For a `url` add `format: url`, so that the
server checks the address.

```yaml
- field: number
  label: Number
  type: text
  span: 4
- field: vat_rate
  label: VAT Rate
  type: number
  step: 0.01
  span: 4
- field: due_date
  label: Due Date
  type: date
  span: 4
```

| Option | Description |
|---|---|
| `step` | How far the arrows of a `number` input go with one click, `1` when left out |

### Textarea

```yaml
- field: notes
  label: Notes
  type: textarea
  rows: 4
  span: 12
```

| Option | Default | Description |
|---|---|---|
| `rows` | `8` | The number of visible lines |

### Email and Phone

Both show a button next to the input that writes to the address or calls the number. It also works in a read-only
field.

```yaml
- field: email
  label: Email
  type: email
  span: 6
- field: phone
  label: Phone
  type: phone
  span: 6
```

### Currency

An amount in the currency of the tenant. It is shown and typed the way the reader writes numbers, for example `1.234,50`
in German, and stored as a plain number (`1234.5`).

```yaml
- field: total
  label: Total
  type: currency
  span: 4
```

An empty field is stored as `null`, not as `0`. An input that is not an amount is marked, and the form cannot be saved
until it is corrected. For a percentage use `type: number`. See [Currency, Numbers & Dates](formatting.md) for where
currency and notation are set.

### Checkbox

```yaml
- field: is_active
  label: Active
  type: checkbox
  span: 3
```

## Choices

A dropdown with more than ten options turns into a search field by itself: type to filter, choose with the arrow keys
and Enter.

Only an offered value can be saved, on every channel. A value the record already holds may stay, even if it is no longer
offered. With `allowOther: true` the options are proposals and any value is accepted.

### Select

Write the options into the YAML, or name a [picklist](custom-fields.md#picklists), a list of options that comes from
PHP:

```yaml
- field: status
  label: Status
  type: select
  span: 6
  options:
    - value: open
      label: Open
      color: yellow
    - value: paid
      label: Paid
      color: green
- field: owner_id
  label: Owner
  type: select
  span: 6
  placeholder: Nobody
  options:
    picklist: tenantUsers
```

Labels are translated, values are not. `color` is the color of the badge a list draws the option in: `green`,
`yellow`, `orange`, `red`, `blue`, `purple` or `gray`. If value and label are the same, a plain list is enough:

```yaml
- field: size
  label: Size
  type: select
  options:
    - S
    - M
    - L
```

A `select` without `options:` takes the ones the resource declares for the field. For options that depend on the record,
set them in [`detailLayout()`](resources.md#rules-that-depend-on-data) of the resource.

### setupCollectionSelect

The entries of a [setup collection](setup-collections.md), a list that administrators maintain themselves:

```yaml
- field: country_code
  label: Country
  type: setupCollectionSelect
  span: 6
  options:
    collection: COUNTRIES
    label: name
    value: code
```

| Option | Default | Description |
|---|---|---|
| `options.collection` | | The key of the collection, in capitals. Required |
| `options.label` | `name` | The field of the entry that is shown |
| `options.value` | the id | The field of the entry that is stored |

### belongsToMany

Several options, shown as chips and picked from a searchable list. The value is a list, so a column of its own needs an
`array` cast:

```yaml
- field: custom_attributes.interests
  label: Interests
  type: belongsToMany
  span: 12
  options:
    - value: newsletter
      label: Newsletter
    - value: events
      label: Events
```

The options come from the same places as those of a `select`.

## Related Records

### Relation Fields

A relation field holds the id of another record and shows its title. The magnifier opens the list to pick from, and a
click on the title opens the record.

```yaml
- field: customer_id
  label: Customer
  type: customerRelation
  span: 6
```

Every relation has a type of its own, which you register once in PHP. See
[Relation Fields](custom-fields.md#relation-fields), also for a relation to records of several types and its option
`typeField`.

### pickMany

Several records of another resource, stored as a list of ids. "Select" opens the list of that resource, where the person
ticks the records. You need no PHP for it.

```yaml
- field: contact_ids
  label: Contacts
  type: pickMany
  resource: contact
  filters:
    customer_id: $customer_id
  span: 12
```

| Option | Description |
|---|---|
| `resource` | The key of the resource to pick from. Required |
| `filters` | Narrows the list by its filters: a fixed value, or `$` and a field of the saved record. An empty one is left out |

Only records the person may read and that match `filters` can be saved. The column needs an `array` cast. If there is no
column, the list reaches your resource in `performCreate()` and `performUpdate()`, see
[A Value No Column Holds](custom-fields.md#a-value-no-column-holds).

## Uploads

`image`, `file` and `dropzone` upload a file as soon as it is chosen. It is kept for the person until the form is saved,
and removed after a day if it never is.

| Option | Types | Description |
|---|---|---|
| `accept` | `file`, `dropzone` | The allowed extensions, separated by commas: `pdf,docx`. Without it nearly every file is accepted |
| `maxSize` | all | The largest file in kilobytes |
| `multiple` | `file`, `dropzone` | Whether several files are taken. The default is `false` for a `file` and `true` for a `dropzone` |

The server sets the upper limit: no file can be larger than `upload_max_filesize` and `post_max_size` of PHP. Files a
web server might run, such as `.php` or `.exe`, are always refused, and so is a file whose content does not fit its
name. If you run several servers, they must share the uploads, see
[Files shared between servers](deployment.md#files-shared-between-servers).

### Image

```yaml
- field: logo
  label: Logo
  type: image
  maxSize: 2048
  span: 6
```

Accepts `jpg`, `jpeg`, `png`, `gif` and `webp`. Saving stores the image and writes a reference to it into the column:
the id of the file if a [media library](extending.md#mediaresolvercontract) is installed, otherwise its URL. With a media library
the person can also choose an image from there. The column should be a string so that it can hold both.

### File and Dropzone

A `file` is a button, a `dropzone` an area to drop files on. noerd cannot know where your files belong, so the resource
stores them. It gets each one as an `UploadedFile` of Laravel:

```yaml
- field: contract
  label: Contract
  type: file
  accept: pdf
  span: 6
```

```php
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

public function performCreate(array $data): Model
{
    if (isset($data['contract'])) {
        $data['contract_path'] = $data['contract']->store('contracts');
    }

    return parent::performCreate(Arr::except($data, 'contract'));
}
```

With several files the value is a list of them. Do the same in `performUpdate()` if the file can be replaced. A REST
client sends the file as multipart, an MCP client as `{name, content_base64}`; your code is the same for both.

### mediaFile

A file that is already in the media library, stored as its id. The button opens the library to choose it.

```yaml
- field: brochure_id
  label: Brochure
  type: mediaFile
  accept: pdf
  span: 6
```

| Option | Description |
|---|---|
| `accept` | `image` or `pdf` offers only this kind of file |
| `extensions` | A list of the only extensions offered, such as `docx` and `xlsx` |

This type needs a [media library](extending.md#mediaresolvercontract). Without one the field says that none is installed.

## Rich Text

### richText

An editor for formatted text. The value is HTML.

```yaml
- field: letter
  label: Letter
  type: richText
  span: 12
  placeholders:
    '{{name}}': Name of the customer
    '{{city}}': City
```

| Option | Description |
|---|---|
| `placeholders` | Tokens with their labels. The editor offers them in a menu, and your code replaces them where the text is used |

The HTML is cleaned when it is saved, on every channel: scripts, event handlers and dangerous links are removed.

> **Warning:** If your code saves HTML without going through the resource, clean it with
> `Noerd\Helpers\HtmlSanitizer::sanitize()`. For a PDF use `HtmlSanitizer::sanitizeForDocument()`, which also removes
> content the PDF renderer would load from another server.

## Translatable Fields

`translatableText`, `translatableTextarea` and `translatableRichText` hold one text per language. They look like the
plain types, with a blue frame:

```yaml
- field: title
  label: Title
  type: translatableText
  span: 12
```

The value is stored as JSON, `{"en": "Title", "de": "Titel"}`, so the column needs an `array` cast. The field edits one
language at a time, at first the default language of the tenant.

The type `languageSwitch` draws a button per language. Because the languages are data, add it in PHP, in
`screenLayout()` of the resource:

```php
use Noerd\Models\NoerdLanguage;

public function screenLayout(array $layout, array $query, ?string $modelId): array
{
    array_unshift($layout['fields'], [
        'type' => 'languageSwitch',
        'span' => 12,
        'languages' => NoerdLanguage::query()->where('is_active', true)->orderBy('sort_order')->get(['code', 'name'])->toArray(),
        'url' => route('noerd.languages.select', absolute: false),
    ]);

    return $layout;
}
```

> **Note:** The route `noerd.languages.select` is open to administrators only. For other people, pass the URL of a route
> of your own that takes the `code` and stores it in the session under `NoerdLanguage::SESSION_KEY`.

See [Languages](languages.md) for adding languages.

## Layout and Display

These types hold no value, so they need no `field:`.

### Block

A group of fields with a heading. Blocks can be nested.

```yaml
- type: block
  title: Address
  description: Where the invoices are sent.
  fields:
    - field: street
      label: Street
      span: 8
    - field: city
      label: City
      span: 4
```

| Option | Default | Description |
|---|---|---|
| `fields` | | The fields of the group. Required |
| `title`, `description` | | The heading and a text below it |
| `cols` | that of the form | The number of grid columns inside the block |

A condition on a block shows or hides all its fields.

### Spacer

An empty space that keeps its `span:`, for example to let the next field start a new row:

```yaml
- field: name
  label: Name
  span: 6
- type: spacer
  span: 6
```

### Notice

A text in the form:

```yaml
- type: notice
  label: Changes take effect on the next invoice.
  span: 12
```

| Option | Description |
|---|---|
| `tone` | `warning` draws the text in an amber box |
| `code` | A value to copy below the text, such as a generated password. Needs `tone: warning` |

### Lookup

Shows the answer of a [lookup](actions.md#lookups), a class of yours that computes a value for the saved record:

```yaml
- type: lookup
  label: Revenue This Year
  lookup: customer_revenue
  arguments:
    year: 2026
  valueType: currency
  span: 3
```

| Option | Default | Description |
|---|---|---|
| `lookup` | | The name of the lookup. Required |
| `arguments` | | Its arguments. `$modelId` is the id of the record, `$record.{field}` one of its values |
| `valueType` | `text` | How the value is written: `text`, `number`, `currency`, `date`, `datetime`, `time` or `bool` |

### Map

Structured data that only a REST, MCP or agent client sends, for example the rows of an import. A screen draws nothing.
Unlike the other types of this section it needs a `field:`:

```yaml
- field: rows
  type: map
  description: The customers to import, each with name and email.
```

## Conditional Display

`showIf` shows a field while a condition holds, and `showIfNot` hides it while the condition holds. The form reacts
while you type.

```yaml
- field: is_company
  label: Company
  type: checkbox
- field: vat_id
  label: VAT ID
  type: text
  required: true
  showIf: is_company
- field: paid_at
  label: Paid On
  type: date
  showIf:
    field: status
    value: paid
```

The name of a field alone asks whether that field is filled. `field` with `value` compares it. With `value: true` or
`value: false` you ask whether it is filled or empty; a `0` and an unticked checkbox count as empty. A field with both
keys is shown only when both allow it.

A hidden field is never required, so `vat_id` above is only demanded from a company. If a value is sent for it anyway,
it is still checked against its type.

Tabs, buttons, relation tiles and the variants of `saveLabel` in a [form](detail-view.md) take the same two keys.

A condition may also name a field of the record that the form does not contain. Its value is loaded for the condition,
and nobody can change it through this form.

## Default Values

`default:` is the value a new record starts with:

```yaml
- field: customer_since
  label: Customer Since
  type: date
  default: today
- field: due_date
  label: Due Date
  type: date
  default: '+14 days'
- field: country_code
  label: Country
  default: DE
```

For dates write `today`, `now` (with the time) or an offset in days, weeks, months or years, such as `-1 month`.
Anything else is taken as it stands.

A `select` with its options in the YAML starts with the first one. Give it a `placeholder:` if it should start empty.

Defaults also apply when a client creates a record without naming the field. For a default that depends on data, use
[`defaults()`](resources.md#start-values) of the resource. It wins over the YAML.

## Validation

You describe the rules in the YAML. They are checked on the server, for the form as well as for REST, MCP and agents,
and the messages appear under the fields.

```yaml
- field: number
  label: Number
  type: text
  required: true
  max: 12
  pattern: '^[A-Z0-9-]+$'
```

| Option | Description |
|---|---|
| `required` | The field must be filled. A client that updates a record may leave it out, but not empty it |
| `min`, `max` | The smallest and largest number, or the shortest and longest text |
| `pattern` | A regular expression the text must match, without delimiters |
| `format` | `email`, `url`, `uuid`, `integer` or `time` |

Some rules come with the type:

| Type | What is checked |
|---|---|
| `email` | An e-mail address |
| `number`, `currency` | A number |
| `date`, `datetime` | A date |
| `checkbox` | True or false |
| `select`, `setupCollectionSelect`, `belongsToMany` | An offered value, see [Choices](#choices) |
| `text`, `textarea` | No longer than the column of the table |
| relation fields, `pickMany`, `mediaFile` | A record or file that exists in the tenant |

For rules that compare fields or ask the database, see [Validation](resources.md#validation) of a resource.
