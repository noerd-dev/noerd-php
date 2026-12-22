# Settings Pages

A settings page is a form without a list. It edits the one row of settings a [tenant](tenants.md) has: how many days a
customer has to pay, whether reminders are sent, which logo the invoices show. The page has a fixed address such as
`/sales/settings`, and there is nothing to create or delete on it.

Three things make a settings page: a model with one row per tenant, a YAML that describes the form, and one route line.

## Generating a Settings Page

Write the migration and the model first, because the generator reads the columns of the table. `tenant_id` is unique, so
a tenant has at most one row:

```php
Schema::create('sales_settings', function (Blueprint $table): void {
    $table->id();
    $table->foreignId('tenant_id')->unique()->constrained('noerd_tenants')->cascadeOnDelete();
    $table->unsignedSmallInteger('payment_days')->default(14);
    $table->string('invoice_prefix', 10)->nullable();
    $table->boolean('reminders_enabled')->default(false);
    $table->unsignedSmallInteger('reminder_days')->nullable();
    $table->timestamps();
});
```

```php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Noerd\Contracts\TenantSingletonContract;
use Noerd\Traits\NoerdModel;
use Noerd\Traits\TenantSingleton;

class SalesSettings extends Model implements TenantSingletonContract
{
    use NoerdModel;
    use TenantSingleton;

    protected $guarded = ['id'];

    public static function tenantDefaults(): array
    {
        return ['payment_days' => 14, 'reminders_enabled' => false];
    }

    protected function casts(): array
    {
        return ['payment_days' => 'integer', 'reminders_enabled' => 'boolean', 'reminder_days' => 'integer'];
    }
}
```

Run the migration, then the generator:

```bash
php artisan migrate
php artisan noerd:make-settings SalesSettings --app=sales
```

It writes:

- the form, `app-configs/sales/settings/sales-settings.yml`, with a field per column (JSON columns and secrets are left
  out)
- the page, `resources/js/noerd/pages/sales/SalesSettings.tsx`
- the route line in `routes/web.php`
- a navigation entry, after asking

The route line names the model. It gives you two routes, `sales.settings` (the page) and `sales.settings.update` (the
save):

```php
Route::middleware(['noerd'])->group(function (): void {
    Route::noerd('sales/settings', SalesSettings::class);
});
```

You may delete the page file: a generic page then draws the YAML. See [Pages & Routes](pages.md).

## Tenant Singleton Models

`TenantSingleton` is the trait of a model with one row per tenant. Read such a model with `forTenant()`:

```php
use App\Models\SalesSettings;

$dueDate = now()->addDays(SalesSettings::forTenant()->payment_days);
```

Without an argument it reads the current tenant: the one the person works in, or the one a job or command
[has entered](tenants.md). A tenant that has never saved its settings gets an unsaved instance with the values of
`tenantDefaults()`, so you never check for null. The row itself is created by the first save. Without any tenant,
`forTenant()` throws an exception.

The row is read once per request, and a save drops the remembered row.

| Method | What it does |
|---|---|
| `forTenant(?int $tenantId = null)` | The row of the tenant, or an unsaved instance with the defaults |
| `tenantDefaults(): array` | The values of a tenant without a row; override it in your model |
| `existsForTenant(?int $tenantId = null)` | Whether the tenant has saved a row |
| `updateForTenant(array $attributes, ?int $tenantId = null)` | Fills and saves the row, creates it if there is none |
| `forgetTenantSingletons()` | Drops the remembered row; needed only after a change that bypasses the model |

`updateForTenant()` is for code that acts on its own, such as a job or a seeder: it checks no permission and no rule of
the form. For code that acts for a person, see [Reading and Writing for a Person](#reading-and-writing-for-a-person).

## The Form

The YAML lies in the `settings/` folder of the app and is named after the model. Its fields are named like the columns:

```yaml
# app-configs/sales/settings/sales-settings.yml
title: Sales Settings
description: Defaults for new invoices.
apps:
  - SALES
channels:
  - screen
  - mcp
  #- agent
fields:
  - field: payment_days
    label: Payment term in days
    type: number
    format: integer
    min: 0
    max: 90
    required: true
    helpText: Preselected as the due date of a new invoice.
  - field: invoice_prefix
    label: Invoice prefix
    type: text
    max: 10
  - field: reminders_enabled
    label: Send reminders
    type: checkbox
    helpText: Customers get a mail when an invoice is overdue.
  - field: reminder_days
    label: Days after the due date
    type: number
    format: integer
    min: 1
    showIf: reminders_enabled
```

The fields work as in every form: the same [field types](field-types.md), rules, conditions (`showIf`) and tabs. Three
things differ:

- **The look.** Every field takes the full width, one below the other, so `span` has no effect. The
  [theme](themes.md) of the installation does not apply.
- **A checkbox is a switch.** Its `helpText` is written out beside it. Use it for every yes/no setting.
- **Groups.** Put fields that belong together into a `type: block` with a `title` and its own `fields:`.

A key of a JSON column is written with a dot, `field: limits.first`. The keys the form does not show stay as they are.

`apps:` and `access:` say who may use the settings, `channels:` where they exist. Both are required, see
[Access & Channels](access.md). Opening the page needs the read permission of the model, saving the write permission
(see [Permissions](permissions.md)).

## Rules and Steps in PHP

Most settings only store their row, and the rules at the fields are enough. When you need more, a settings class takes
over: a rule the YAML cannot express, a value to clean up, a step after the save. Generate it along with the page
(`--with-class`), or write it by hand and name it in the route line instead of the model:

```php
namespace App\Settings;

use App\Models\SalesSettings;
use Noerd\Settings\Settings;

final class SalesSettingsDefinition extends Settings
{
    public function model(): string
    {
        return SalesSettings::class;
    }

    public function rules(): array
    {
        return ['reminder_days' => ['required_if:reminders_enabled,true']];
    }

    public function save(array $values): void
    {
        if (isset($values['invoice_prefix'])) {
            $values['invoice_prefix'] = mb_strtoupper($values['invoice_prefix']);
        }

        parent::save($values);
    }
}
```

```php
use App\Settings\SalesSettingsDefinition;

Route::noerd('sales/settings', SalesSettingsDefinition::class);
```

The class finds its YAML by its name without `Definition`, so `SalesSettingsDefinition` still reads
`sales-settings.yml`. What it does holds for the page and for MCP alike.

| Method | What it does |
|---|---|
| `model(): string` | The model that holds the settings; the only method you have to write |
| `rules(): array` | Laravel rules in addition to those of the YAML, keyed by field name |
| `load(): array` | The values the form starts with; by default the columns of `forTenant()` |
| `save(array $values): void` | Writes the values; it gets only the columns of the fields that were sent, so check that a key is there before you change it |
| `layout(): array` | The form; override it to add what only runtime knows |
| `permitted(bool $write, NoerdUser $user): bool` | Whether the person may read or write; by default the permission of the model |
| `protected ?string $yaml` | Another YAML than the one named after the class, for example `sales::reminder-settings` |

A notice that depends on the installation is a typical override of `layout()`:

```php
public function layout(): array
{
    $layout = parent::layout();

    if (config('mail.default') === 'log') {
        $layout['fields'][] = ['type' => 'notice', 'label' => 'Mails are written to the log and not sent.'];
    }

    return $layout;
}
```

Settings that belong to two models are two settings pages, or a [custom page](custom-pages.md).

## Reading and Writing for a Person

The page and MCP read and write settings through the `SettingsGateway`. It checks the permission, validates with the
rules of the YAML and the class, and saves in one transaction. Use it when your own code acts for the signed-in person:

```php
use Noerd\Resources\ResourceContext;
use Noerd\Settings\SettingsGateway;

$settings = app(SettingsGateway::class);

$values = $settings->read('sales', ResourceContext::screen());

$settings->update('sales', ResourceContext::screen(), ['payment_days' => 30]);
```

The first argument is the key of the settings: the app of their YAML (`sales`), or the name of the YAML
(`reminder-settings`) for a second settings page of the same app. `update()` takes only the fields you want to change and
answers all values after the save. A missing permission throws an `AuthorizationException`; an unknown field, a changed
`readOnly` field and a broken rule throw a `ValidationException`.

`permits($key, $context, write: true)` tells whether the person may write the settings, and
`describe($key, $context)` lists their fields, with the same keys as the schema of a resource (`read_only`, `description`).

> **Note:** A secret, which is a field of `type: password` or one named like a secret (`api_token`), is never sent to the
> browser or to an assistant. It reads as null, and saving the form with the field left empty keeps the stored value.

## Settings on Other Channels

Settings that name `mcp` in their `channels:` can be read and changed by an assistant. `noerd/mcp-php` offers three tools
for all of them: `describe_settings`, `get_settings` and `update_settings`. They follow the same permissions and rules as
the page and change only the fields the YAML shows. See [MCP](mcp.md).

`agent` opens the settings for the [AI agents](agents.md) of the installation. An agent reaches them only when its
registration names their key as well.

There is no REST API for settings. Without `screen`, the page answers 404 and its navigation entry disappears.

An `image` field, such as a logo, stores the id of a media file. Over MCP the field takes such an id, so check it in
`rules()` when you open settings with an image.

## YAML Keys

| Key | What it does |
|---|---|
| `title` | The title of the page |
| `description` | A text below the title |
| `apps` | The apps whose users may use the settings |
| `access` | `admin`: administrators only. `members`: everybody in the tenant |
| `channels` | Where the settings exist: `screen`, `mcp`, `agent` |
| `fields` | The fields, see [Field Types](field-types.md) |
| `tabs` | A tab bar, as in a [form](detail-view.md) |
| `saveLabel` | The text of the save button |
| `modalPosition` | Where the page stands when it opens as a modal: `center` or `right` |
