# Themes

A theme decides how the fields of a form look: where the label stands, how tall the inputs are and how much space lies
between them. You choose one theme for the whole installation, and every [form](detail-view.md) follows it.

noerd brings three:

| Theme | Look |
|---|---|
| `default` | The label above the input, with generous spacing |
| `compact` | The label to the left, low inputs close together, for forms with many fields |
| `numbered` | One field per row with a running number, like an official form |

## Choosing a Theme

Set the theme in the `.env` file:

```ini
NOERD_THEME=compact
```

Or set it for good in the `config/noerd.php` of your project:

```php
'appearance' => [
    'theme' => 'compact',
],
```

An unknown name falls back to `default`. A single form cannot name a theme of its own, and lists have none.

In the `numbered` theme every field takes a whole row, whatever its `span`. The numbers start again in every block. To give
a field a fixed number, as on a tax form, set `number:` on it:

```yaml
# app-configs/sales/details/invoice-detail.yml
fields:
  - field: number
    label: Invoice Number
    type: text
  - field: total
    label: Total
    type: currency
    number: 21
```

Settings pages and the read-only view of a record keep a look of their own, whatever theme you choose.

## Creating a Theme

To build a theme of your own, start with a copy of the default one:

```bash
php artisan noerd:make-theme corporate
```

The command writes two files:

```
resources/js/noerd/fields/themes/corporate/
├── theme.yml
└── look.tsx
```

`theme.yml` holds the layout of the form, `look.tsx` the look of the inputs. The command copies them from
`node_modules`, so run `npm install` before.

Tell noerd about the folder in the `boot()` method of a service provider. You do this once for all your themes:

```php
use Noerd\Services\ThemeRegistryService;

public function boot(): void
{
    app(ThemeRegistryService::class)->registerPath(base_path('resources/js/noerd/fields/themes'), 100);
}
```

Now set `NOERD_THEME=corporate`, run `npm run build` and open a form.

The number is a priority. When two folders contain a theme of the same name, the higher one wins. It is 50 unless you say
otherwise.

### The Layout

Every key of `theme.yml` is optional. This is the file of the `compact` theme:

```yaml
label: Compact
gridClasses: 'pt-1 gap-x-6 gap-y-1.5'
fullWidthRows: false
numbersRows: false
buttonClasses: 'h-7 px-2.5 py-1 text-xs'
```

| Key | What it does |
|---|---|
| `label` | The name of the theme; without it, the name of the folder |
| `gridClasses` | The spacing between the fields |
| `fullWidthRows` | Every field takes a whole row |
| `numbersRows` | The fields are counted; the look has to use `NumberedRow` to show the number |
| `buttonClasses` | The size of the buttons in the form; a button with a `size` of its own keeps it |
| `hidden` | Nobody can choose the theme |
| `textOnly` | The form shows values as text instead of inputs |

### The Look

`look.tsx` names the row and the classes of the inputs:

```tsx
// resources/js/noerd/fields/themes/corporate/look.tsx
import type { ThemeLook } from '@noerd/react/components/detail/elements'
import { InlineRow } from '@noerd/react/components/detail/rows'

export const look: ThemeLook = {
    Row: InlineRow,
    input: 'h-9 w-full rounded-none border border-zinc-400 px-2 text-sm',
    // choice, textarea, currency, contact, translatableInput, translatableTextarea, relation
}
```

The copied file contains all of these keys, and you change the classes you want to look different.

`Row` places the label, the input and the messages. Choose one from `@noerd/react/components/detail/rows`:

| Row | Where the label stands |
|---|---|
| `StackedRow` | Above the input |
| `InlineRow` | To the left of the input |
| `NumberedRow` | To the left, behind the number of the row |

You can also write a row of your own with the same props.

A look covers text, number, date, currency, email and phone fields, text areas, choices, relations and translatable
fields. Everything else, such as an image or the rich text editor, looks as in the default theme and stands in your row.

## Writing an Element

The component that draws a field is called its element. When classes are not enough, replace a single element: put a file
with its name next to `look.tsx`. This one shows every plain input in a monospaced font:

```tsx
// resources/js/noerd/fields/themes/corporate/input.tsx
import { InputElement } from '@noerd/react/components/detail/elements'
import type { FieldProps } from '@noerd/react/components/detail/types'
import { look } from './look'

export default function Input(props: FieldProps) {
    return <InputElement {...props} look={{ ...look, input: `${look.input} font-mono` }} />
}
```

It hands the element of the package a changed look, so the label, the errors and the read-only state keep working. To
write an element from scratch, follow [Custom Fields](custom-fields.md) and build it from the [UI parts](ui-parts.md).

These are the names you can use:

| Drawn by the look | Files of their own in the default theme |
|---|---|
| `input`, `input-currency`, `input-select`, `input-textarea`, `email`, `phone`, `picklist`, `relation-field`, `setup-collection-select`, `translatable-text`, `translatable-textarea` | `belongs-to-many`, `checkbox`, `dropzone`, `file`, `image`, `language-switch`, `lookup`, `media-file`, `notice`, `pick-many`, `polymorphic-relation-field`, `rich-text`, `spacer`, `tenant-access`, `translatable-rich-text` |

You do not need a theme of your own for this. A file in the folder of a built-in theme works the same way:
`resources/js/noerd/fields/themes/compact/input-select.tsx` replaces the choice in `compact`, and a `look.tsx` there
replaces its whole look.

## Element Resolution

For every field, noerd looks for the element in this order and takes the first it finds:

1. in the theme of the form
2. in the `default` theme
3. in the module that brings the field type
4. under the name of the field type itself

A theme therefore contains only what it changes. If nothing is found, the form shows an error in place of the field.

## Themes in a Module

A module can bring a theme for every project that installs it:

```bash
php artisan noerd:make-theme corporate --module=inventory
```

The files go to `resources/js/fields/themes/corporate/` of the module. Register the folder in `bootModule()` of its service
provider:

```php
app(ThemeRegistryService::class)->registerPath(__DIR__ . '/../../resources/js/fields/themes');
```

A project loads its own theme files by itself. A module names them in its `resources/js/noerd-module.ts`:

```ts
api.fields.registerGlob(import.meta.glob('./fields/themes/**/*.tsx'), { prefix: 'noerd' })
```

## Theme vs. Brand

The theme is the layout of the forms. The colors, the logo and the sidebar belong to the [brand](brand.md). You choose them
independently of each other.
