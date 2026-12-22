# Currency, Numbers & Dates

An amount of 1234.5 is `$1,234.50` in New York and `1.234,50 $` in Berlin. noerd stores plain values and formats them when
they are shown, so you never write a currency symbol or a date format into your code. You call a helper:

```php
use Noerd\Helpers\CurrencyHelper;
use Noerd\Helpers\FormatHelper;

CurrencyHelper::format($invoice->total);    // $1,234.50
FormatHelper::date($invoice->due_date);     // 09/03/2026
```

Three settings decide how a value looks:

| Setting | Where it is chosen | What it decides |
|---|---|---|
| Currency | **Setup → System Settings** | The currency of every amount of the tenant |
| Default locale | **Setup → System Settings** | How documents are written: PDFs, receipts, mails to customers |
| Locale of the person | **Profile → Language and Locale** | How the screens are written for this person |

A locale such as `de-DE` or `en-US` stands for a way of writing numbers and dates. It is not the
[language](languages.md) of the interface: English labels with German number formats are possible. Names of months and
weekdays belong to the locale.

## Screens

Lists and forms format their values themselves. A column of `type: currency`, `number`, `date`, `datetime` or `time` needs
nothing from you, and neither does a [`currency` field](field-types.md#currency).

You need the helpers where you put a text together: in the props of a [custom page](custom-pages.md), on a card of a
[dashboard](dashboards.md), in a message or a mail to a colleague. They use the currency of the tenant and the locale of
the signed-in person:

```php
return [
    'total' => CurrencyHelper::format($invoice->total),
    'dueDate' => FormatHelper::date($invoice->due_date),
    'share' => FormatHelper::percent($share),
];
```

When an amount is computed in the browser, `useFormat()` formats it there:

```tsx
import { useFormat } from '@noerd/react/hooks'

const format = useFormat()

<p>{format.money(quantity * price)}</p>
```

`money()` adds the symbol of the currency, `amount()` leaves it out.

## Documents

A document looks the same whoever creates it. An invoice of an American company is written the American way, even when a
German employee prints it. For everything that leaves the application, use the document methods. They use the default
locale of the tenant instead of the locale of the person:

```blade
{{ \Noerd\Helpers\CurrencyHelper::formatForDocument($invoice->total, $invoice->tenant_id) }}
{{ \Noerd\Helpers\FormatHelper::documentDate($invoice->due_date, $invoice->tenant_id) }}
```

The tenant id is optional. Without it, the current tenant counts. In a job or a command, pass it or
[enter the tenant](tenants.md) first.

The same goes for a public page, where nobody is signed in: the helpers then use the default locale of the tenant.

## Files and Interfaces for Machines

A payment provider or an accounting export expects a fixed format, not a pretty one. Send the plain number and the code of
the currency:

```php
$payload = [
    'amount' => number_format($invoice->total, 2, '.', ''),
    'currency' => CurrencyHelper::codeForTenant($invoice->tenant_id),
];
```

For a CSV file that people open in a spreadsheet, `FormatHelper::csvDelimiter()` returns the separator of your
installation, a semicolon by default.

## Methods

`CurrencyHelper` formats amounts. The examples are for a person with `de-DE` in a tenant with euros and `en-US`:

| Method | Example | What it returns |
|---|---|---|
| `format($value, $tenantId, $locale)` | `1.234,50 €` | An amount for the screen |
| `formatForDocument($value, $tenantId)` | `€1,234.50` | An amount for a document |
| `formatIn($value, $currency, $locale)` | `1.234,50 $` | An amount in a currency you name |
| `codeForTenant($tenantId)` | `EUR` | The currency of the tenant |
| `symbol($tenantId, $locale)` | `€` | Its symbol |
| `configForTenant($tenantId, $locale)` | | Code, symbol, its position and the separators, for a script that formats by itself |
| `currencies()` | | The currencies a tenant may choose, code and English name |
| `options($locale)` | | The same as options for a dropdown |

`FormatHelper` formats everything else. The examples are for `de-DE` and `en-US`:

| Method | `de-DE` | `en-US` |
|---|---|---|
| `date($value)` | `03.09.2026` | `09/03/2026` |
| `dateTime($value)` | `03.09.2026 14:05` | `09/03/2026 2:05 PM` |
| `time($value)` | `14:05` | `2:05 PM` |
| `longDate($value)` | `3. September 2026` | `September 3, 2026` |
| `weekday($value)` | `Donnerstag` | `Thursday` |
| `weekday($value, 'short')`, `weekday($value, 'min')` | `Do.`, `Do` | `Thu`, `Th` |
| `monthName($value)`, `monthName($value, withYear: true)` | `September`, `September 2026` | `September`, `September 2026` |
| `decimal($value, $decimals = 2)` | `1.234,50` | `1,234.50` |
| `number($value, $maxDecimals = 2)`, without trailing zeros | `1.234,5` | `1,234.5` |
| `percent($value, $decimals = 0)` | `19 %` | `19%` |
| `fileSize($bytes, $maxDecimals = 2)` | `1,5 MB` | `1.5 MB` |

A date may be a Carbon instance or a string, and an empty value gives an empty string. Each of these methods takes a
locale as its last argument. For documents there are `documentDate()`, `documentDateTime()` and `documentDecimal()`, with
the tenant id as the last argument.

`FormatHelper::locale()` is the locale of the person, `FormatHelper::tenantLocale()` the one of the tenant. Pass them to
Carbon when you need a pattern that no helper offers:

```php
$date->locale(FormatHelper::locale())->isoFormat('dd D.M.');
```

`FormatHelper::numberSymbols($locale)` returns the decimal and the thousands separator of a locale.

## Locales

These locales can be chosen:

`de-DE`, `de-AT`, `de-CH`, `en-US`, `en-GB`, `en-IE`, `fr-FR`, `fr-CH`, `it-IT`, `it-CH`, `nl-NL`, `nl-BE`, `es-ES`,
`pt-PT`, `pl-PL`, `cs-CZ`, `da-DK`, `sv-SE`, `nb-NO`, `fi-FI`, `ro-RO`, `bg-BG`

The list is fixed (`Locales::SUPPORTED`). A person without a locale of their own gets the one of the tenant. A tenant that has
chosen none gets the locale that belongs to the language of the application, such as `de-DE` for `de`.

`Noerd\Helpers\Locales` answers questions about them: `isSupported('de-DE')`, `defaultFor('de')` for the locale of a
language, `normalize('de_de')` for the usual spelling, and `options()` for a dropdown with an example of each.

## Currencies

A tenant chooses its currency from a list in `config/noerd.php`. `default` counts until it has chosen one:

```php
'currency' => [
    'default' => 'EUR',
    'available' => [
        'EUR' => 'Euro',
        'USD' => 'US Dollar',
        'GBP' => 'British Pound',
        'CHF' => 'Swiss Franc',
        'CZK' => 'Czech Koruna',
        'DKK' => 'Danish Krone',
    ],
],
```

### Further Currencies

Add a currency with its ISO 4217 code and its English name, for example `'PLN' => 'Polish Zloty'`. The name is
[translated](languages.md) like every other text. The symbol and the format are known already.

Add only currencies with two decimals. Amount fields and lists work with two, so the yen or the dinar does not fit.

> **Warning:** Do not remove a currency a tenant uses. Amounts are stored without their currency, so the tenant would see
> the same numbers in the default currency.

## Testing

The formatted text contains non-breaking spaces, for example between the number and the symbol. Replace them before you
compare:

```php
use App\Models\Invoice;
use Noerd\Models\NoerdSettings;

it('writes the total of a document in the locale of the tenant', function (): void {
    actingAsNoerdUserForApp('SALES');
    NoerdSettings::updateForTenant(['currency' => 'USD', 'locale' => 'de-DE']);

    expect(zzNormalizeSpaces(CurrencyHelper::formatForDocument(1234.5)))->toBe('1.234,50 $');
});
```

`zzNormalizeSpaces()` is one of the [test helpers](testing.md) of noerd. Settings are read once per request, and a save
through the model is seen at once. After a change that bypasses the model, call `CurrencyHelper::clearCache()` and
`FormatHelper::clearCache()`.
