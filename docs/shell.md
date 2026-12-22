# Top Bar & Shell

The shell is everything around a page: the top bar, the sidebar and the banners. The entries of the sidebar come from the
[navigation](navigation.md) of an app. This page shows how you add a button to the top bar, and where else in the shell you
can place something of your own.

An addition always has two halves. In PHP you register a key and the data to show. In React you register a component under
the same key, and noerd hands it the data.

## Quick Menu

The quick menu is a row of buttons in the top bar. It stays the same in every app a person opens, which makes it the right
place for what they need all day: the customer they work with, or a number that needs attention.

This example adds a button with the number of overdue invoices. A click opens them above the current page.

### Registering the Data

Register the entry in the `boot()` method of a service provider. In a module this is `bootModule()`:

```php
use App\Models\Invoice;
use App\Resources\InvoiceResource;
use Noerd\Helpers\AccessHelper;
use Noerd\Shell\ShellRegistry;

public function boot(): void
{
    $this->app->make(ShellRegistry::class)->quickMenu('sales.overdue-invoices', function (): ?array {
        if (! AccessHelper::canReadObject(Invoice::class)) {
            return null;
        }

        return [
            'count' => InvoiceResource::where('status', 'overdue')->count(),
            'url' => route('sales.invoices.index', ['filter' => ['status' => 'overdue']], absolute: false),
        ];
    }, apps: ['SALES']);
}
```

The closure runs with every page and answers the props of your component. Answer `null` when there is nothing to show. With
`apps:` the entry exists only for people who may use one of these apps. If the closure throws, the error is reported and
the entry is left out, so it never breaks a page.

The person may be in any app when they click the button. Do not make the target depend on the selected app.

### Drawing the Button

The component receives what the closure answered:

```tsx
// resources/js/noerd/shell/OverdueInvoices.tsx
import Button from '@noerd/react/components/ui/Button'
import { useSurface } from '@noerd/react/hooks'
import { __ } from '@noerd/react/runtime'

export default function OverdueInvoices({ count, url }: { count: number; url: string }) {
    const surface = useSurface()

    return (
        <div className="hidden lg:flex">
            <Button variant="pill" icon="receipt" onClick={() => surface.follow({ url, modal: true })}>
                {__('Overdue Invoices')}: {count}
            </Button>
        </div>
    )
}
```

`surface.follow()` opens an address, here [as a modal](modal.md). Without `modal: true` it leaves the current page. The
classes `hidden lg:flex` keep the button off small screens.

Then register the component under the key. In a project you do that in the entry file, before the app starts:

```ts
// resources/js/noerd/app.tsx
import { createNoerdApp, noerd } from '@noerd/react/app'
import OverdueInvoices from './shell/OverdueInvoices'

noerd.shell.register('sales.overdue-invoices', OverdueInvoices)

void createNoerdApp({
    // …
})
```

A module registers it in its `resources/js/noerd-module.ts`:

```ts
import type { NoerdModuleApi } from '@noerd/react/runtime'
import OverdueInvoices from './shell/OverdueInvoices'

export default function registerSales(api: NoerdModuleApi): void {
    api.shell.register('sales.overdue-invoices', OverdueInvoices)
}
```

### Showing It

The project decides which buttons appear and in which order. Name the key in `app-configs/quick-menu.yml`:

```yaml
# app-configs/quick-menu.yml
buttons:
  - key: sales.overdue-invoices
    apps:
      - SALES
```

After `npm run build` the button is there.

The install command of a module writes this line for you. Call the helper in `ensureModuleSetup()`:

```php
protected function ensureModuleSetup(): void
{
    $this->ensureQuickMenuButton([
        'key' => 'sales.overdue-invoices',
        'apps' => ['SALES'],
    ]);
}
```

A new button goes to the top of the file. When the key is there already, the `apps` of both are combined, and a button the
project commented out stays out. See [Install & Update Commands](module-commands.md).

### Restricting a Button Further

For a rule that `apps:` cannot express, name an ability with `policy:`:

```yaml
buttons:
  - key: sales.overdue-invoices
    apps:
      - SALES
    policy: viewReceivables
```

Define the ability in your project with `Gate::define('viewReceivables', …)`, or as a method on the policy of the
`NoerdTenant` model. The button then shows only to people who may use the app and pass the ability.

### Running an Action

A button can also run an [action](actions.md). This one shows the customer a person works with, and an "x" that lets go of
the customer. An action runs only where a screen names it, so the button lists its actions:

```yaml
buttons:
  - key: sales.selected-customer
    apps:
      - SALES
    actions:
      - resource: customer
        action: deselect_customer
```

The closure hands the component the address of the action, and the component posts to it:

```php
use Noerd\Presenters\LinkResolver;

return [
    'name' => $customer->name,
    'clearUrl' => LinkResolver::url('customers.action', [
        'modelId' => $customer->id,
        'action' => DeselectCustomer::name(),
    ]),
];
```

```tsx
import { router } from '@inertiajs/react'

<Button variant="icon" icon="x" title={__('Clear customer')} onClick={() => router.post(clearUrl)} />
```

The permission of the action is checked as everywhere else. Naming an action here also offers it on the other
[channels](access.md) of the resource, such as MCP. Narrow that with `channels:` on the entry.

### Keeping It Current

The data is read with every page a person visits. A component that has to stay current in between asks for it again:

```tsx
import { router } from '@inertiajs/react'
import { usePolling } from '@noerd/react/hooks'

usePolling(() => router.reload({ only: ['shell'] }), 60)
```

### Button Keys

| Key | What it does |
|---|---|
| `key` | The registered entry (required); a key nobody registered is left out |
| `apps` | The apps the button belongs to; one the person may use is enough |
| `policy` | An ability the person must pass as well |
| `actions` | The steps the button runs: `resource` with `action` or `dialog`, and optionally `channels` |

## Other Places in the Shell

The registry has a method for each place. Entries with a lower `sort` come first.

| Method | Where the entry appears |
|---|---|
| `quickMenu($key, $props, $apps)` | In the quick menu, once `quick-menu.yml` names it |
| `topBar($key, $props, $apps, $sort)` | On the right of the top bar, in front of the setup and the profile menu |
| `login($key, $props, $sort)` | On the login page, above the password form |
| `headerTool($key, $tool, $sort)` | As an icon in the header of every list and form |
| `tenantCreation($url)` | As "New Tenant" in the tenant switcher |

### Top Bar and Login Page

`topBar()` and `login()` work like the quick menu: a closure answers the props, and a component is registered under the key.
They need no line in a YAML file. Use the top bar for something every installation with your module should have, such as a
bell for notifications, and the login page for another way to sign in:

```php
use App\Resources\InvoiceResource;
use Noerd\Shell\ShellRegistry;

$shell = $this->app->make(ShellRegistry::class);

$shell->topBar('sales.open-invoices', fn (): array => [
    'count' => InvoiceResource::where('status', 'open')->count(),
], apps: ['SALES'], sort: 50);

$shell->login('sales.company-login', fn (): array => [
    'url' => route('sales.company-login', absolute: false),
]);
```

### Header Tools

A header tool is an icon button in the header of lists and forms. noerd asks your closure for each of them, and you answer
where the button should appear. This one adds an account statement to every form of a customer:

```php
use App\Models\Customer;
use Noerd\Shell\HeaderToolContext;
use Noerd\Shell\ShellRegistry;

$this->app->make(ShellRegistry::class)->headerTool('sales.statement', function (HeaderToolContext $context): ?array {
    if ($context->modelClass !== Customer::class || $context->modelId === null) {
        return null;
    }

    return [
        'label' => __('Account Statement'),
        'icon' => 'file-text',
        'url' => route('sales.customers.statement', ['modelId' => $context->modelId], absolute: false),
    ];
});
```

The page opens in a modal. Answer `'modal' => false` to leave the current page instead, or `'download' => true` when the
address answers a file to save. For a button on a single form of your own, the `actions:` of its [YAML](detail-view.md) are
simpler.

The context tells you what the person is looking at:

| Property | What it holds |
|---|---|
| `view` | `HeaderToolContext::LIST` or `HeaderToolContext::DETAIL` |
| `resource` | The key of the resource |
| `component` | The name of the YAML file: the view of the list, or the form |
| `modelClass` | The model of the records |
| `modelId` | The record of a form, `null` for a new one |
| `query` | What selects the rows of a list: search, filters, sorting and view |
| `url` | The address of a list without that selection |

When an icon is not enough, answer `['props' => […]]` and register a component under the key, as for the quick menu. In a
list it can use `useListContext()` of `@noerd/react/hooks` to read and change what the list shows.

A list that opened to pick a record and the short form of a new record have no header tools.

### New Tenant

In an application with several [tenants](tenants.md), the top bar shows a switcher as soon as a person can choose between
them. noerd has no page to create a tenant, because that is done with `php artisan noerd:make-tenant`. If you build such a
page, offer it to administrators in the switcher:

```php
use Noerd\Models\NoerdUser;
use Noerd\Shell\ShellRegistry;

$this->app->make(ShellRegistry::class)->tenantCreation(
    fn (NoerdUser $user): ?string => route('sales.tenants.create', absolute: false),
);
```

Answer `null` for a person who should not see the entry.

## Banners

Two bars can appear above every page.

The first names the environment, so that nobody mistakes a test system for the live one. It depends on `APP_ENV`: `local`
and `development` show a blue bar, `staging` an amber one. Every other environment shows none.

The second appears while an administrator is [signed in as another person](users.md). It says whose account it is and leads
back to their own.

Both push the page down. If a page of yours fixes something to the top of the window, leave room for them:

```css
top: calc(var(--environment-banner-height, 0px) + var(--impersonation-banner-height, 0px));
```
