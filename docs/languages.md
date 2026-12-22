# Languages

Every text of noerd is written in English in the code and translated through Laravel's JSON translation files. Which
languages people may choose is decided per [tenant](tenants.md) in **Setup → Languages**. A new tenant starts with
English.

German, Spanish and French ship with noerd and its modules, so you only have to switch them on. For any other language you
put one file into your project, for example `lang/da.json` for Danish:

```json
{
    "Save": "Gem",
    "Cancel": "Annuller",
    "New Customer": "Ny kunde"
}
```

A language decides about words only. How amounts and dates look is the locale, a separate setting: German labels with
American number formats are possible. See [Currency, Numbers & Dates](formatting.md).

## Translating Your Texts

The English text is the key. In a YAML you write it as it is, and noerd translates it when it is shown:

```yaml
- field: customer_since
  label: Customer Since
  type: date
```

In PHP and in React you use `__()`:

```php
$this->answer(__('The invoice was sent to :name.', ['name' => $customer->name]));
```

```tsx
import { __ } from '@noerd/react/runtime'

<Button>{__('New Customer')}</Button>
```

All of them read the same files. In a project that is `lang/{code}.json`, in a module `resources/lang/{code}.json`. A
text without a translation is shown in English.

Your project has the last word: an entry in its `lang/de.json` replaces the German text of noerd or a module. That is the
way to change a wording without touching a package.

## Adding a Language

German, Spanish and French can be chosen at once under **Setup → Languages → New Language**. For Danish:

1. Create `lang/da.json`. The setup offers every language that has a translation file.
2. Translate the texts. This prints every key of noerd and its modules. Add the folders of modules from other vendors:

   ```bash
   cat vendor/noerd/*/resources/lang/de.json | grep -o '"[^"]*":' | sort -u
   ```

3. Translate the messages of Laravel itself, such as validation errors. Run `php artisan lang:publish` and copy
   `lang/en/validation.php` to `lang/da/validation.php`, or take the files of
   [Laravel Lang](https://github.com/Laravel-Lang/lang).
4. Create the language in the setup. Its name fills in by itself.

| Field | What it does |
|---|---|
| Language | The code of the translation file, such as `da` or `en-GB` |
| Name | How the language is called where people choose it |
| Sort Order | The position in the choices |
| Active | Whether people can choose it |
| Default | The language of translatable fields while nobody has chosen another; a tenant has exactly one |

## Choosing the Language

Everybody chooses their own language under **Profile → Language and Locale**, from the active languages of the tenant. An
administrator chooses it when they create an account.

A new account starts with the language in **Setup → System Settings → Default Language**. While that one is empty or
switched off, the language marked as **Default** counts.

On a noerd page the language is set before your code runs. Routes outside the `noerd` middleware group, such as a
public website, keep the locale your application sets.

## Translatable Fields

Some values need a text per language, for example the name of a country or of a product. Give such a field a translatable
type:

```yaml
- field: name
  label: Name
  type: translatableText
```

| Type | What it is |
|---|---|
| `translatableText` | One line |
| `translatableTextarea` | Several lines |
| `translatableRichText` | Formatted text |

The value is stored as JSON by language code, `{"en": "Germany", "de": "Deutschland"}`. In a
[setup collection](setup-collections.md) that is all you do. In a table of your own, make it a JSON column and cast it:

```php
protected function casts(): array
{
    return ['name' => 'array'];
}
```

A form edits one language at a time: the one selected in the language switch, at first the default language of the tenant.
The forms of setup collections have the switch. In a form of your own you
[add it yourself](field-types.md#translatable-fields).

In a list, set `translatable: true` at the column. The cell then shows one text instead of all of them, in the language of
the switch or, while nobody has used it, in the language of the interface:

```yaml
columns:
  - field: name
    label: Name
    translatable: true
```

A record that has no text in that language shows the first one it has. A language you add later is simply empty until
somebody fills it in.

In PHP, `DisplayValue` picks the text the same way:

```php
use Noerd\Helpers\DisplayValue;

DisplayValue::normalize($product->name);
```

## Removing a Language

Untick **Active** instead of deleting the language. It disappears from every choice, and whoever had chosen it sees the
default language. Their choice and all translated texts stay stored, so you can switch the language on again at any time.

The default language and the last one cannot be deleted. When you tick **Default** at another language, the previous
default loses it.

## Languages in Code

The languages of the current tenant are the model `Noerd\Models\NoerdLanguage`:

| Method | What it returns |
|---|---|
| `NoerdLanguage::active()` | The active languages, the default first |
| `NoerdLanguage::activeCodes()` | Their codes |
| `NoerdLanguage::defaultLanguage()`, `defaultCode()` | The default language, or its code |
| `NoerdLanguage::selectedCode()` | The language translatable fields are edited in |
| `NoerdSettings::defaultUserLanguage()` | The language a new account starts with (`Noerd\Models\NoerdSettings`) |

The interface language of the person is `app()->getLocale()`, as in every Laravel application. Outside a request it is
`$user->locale`.
