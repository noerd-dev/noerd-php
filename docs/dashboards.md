# Dashboards

A dashboard is the start page of an app: rows of cards, each with a figure and a way into the app. "12 overdue invoices"
is a card that counts records and opens the list they stand in.

![The dashboard of an app](https://noerd.dev/assets/dashboard.png)

You describe the cards in YAML. PHP is needed only for a figure that is no number of records, such as a sum.

## The Start Page of an App

`noerd:make-app` and `noerd:make-module` create a dashboard with every new app. For an app that has none yet, run:

```bash
php artisan noerd:make-dashboard --app=sales
```

The command writes four things and adds a navigation entry:

- the class, `app/Dashboards/SalesDashboard.php`, empty for now
- the YAML, `app-configs/sales/dashboards/sales-dashboard.yml`
- the page, `resources/js/noerd/pages/sales/SalesDashboard.tsx`
- the route line in `routes/web.php`

```php
use App\Dashboards\SalesDashboard;

Route::middleware(['noerd'])->group(function (): void {
    Route::noerd('sales', SalesDashboard::class);
});
```

The route is named after its address, here `sales`. The class finds its YAML by its own name.

## Cards

The cards stand in `sections:`. A card needs a title. Everything else is optional: an icon, a figure (`count:`) and the
page it opens (`route:`).

```yaml
# app-configs/sales/dashboards/sales-dashboard.yml
title: Sales
apps:
  - SALES
channels:
  - screen
sections:
  - title: Overview
    cards:
      - title: Customers
        icon: users
        route: sales.customers.index
        count:
          resource: customer
      - title: Overdue Invoices
        icon: calendar-x
        route: sales.invoices.index
        arguments:
          filter:
            status: overdue
        count:
          resource: invoice
          filters:
            status: overdue
        hideWhenEmpty: true
  - title: Create
    cards:
      - title: New Customer
        icon: user-plus
        route: sales.customers.create
        in: modal
```

`arguments:` become part of the address. Here `filter:` opens the list already filtered, see
[Search & Filters](list-filters.md). With `hideWhenEmpty:` a card shows only while there is something to do.

`apps:` and `access:` say who may open the dashboard, see [Access & Channels](access.md). A dashboard lives on the
screen, so `screen` is the only channel it names.

A card is left out while its route does not exist, for example because an optional module is not installed. A section
without cards, text and buttons is left out as well.

## Figures

`count:` counts the records of a [resource](resources.md) as its list does: in the tenant of the person, and only what
they may see. `filters:` takes the filters of that list. A person who may not open the list sees the card without a
figure.

Two values are filled in for you: `$today` is the date, `$userId` the id of the signed-in person. This card counts the
invoices that are due today:

```yaml
- title: Due Today
  icon: calendar-clock
  route: sales.invoices.index
  count:
    resource: invoice
    filters:
      due_date: $today
```

A [lookup](actions.md), a small class that reads one value, can answer the figure too. Name it and give it its input:

```yaml
- title: Dormant Customers
  icon: moon
  count:
    lookup: count_dormant_customers
    arguments:
      until: $today
```

> **Note:** `$today` and `$userId` are filled in below `count:`. The `arguments:` of the card itself know only
> `$userId`, and only as a value of their own (`owner_id: $userId`), not below `filter:`.

## Text and Buttons

A section can introduce the app and offer the first steps, with or without cards:

```yaml
sections:
  - title: Sales
    text: Your customers and their invoices.
    actions:
      - label: New Customer
        icon: circle-plus
        route: sales.customers.create
      - label: All Invoices
        route: sales.invoices.index
        in: page
        style: secondary
```

A button opens its page as a modal above the dashboard unless `in:` says otherwise. A card opens it as a page.

## Cards from PHP

A figure that is not a count comes from the class. Override `sections()`:

```php
namespace App\Dashboards;

use App\Services\RevenueService;
use Illuminate\Http\Request;
use Noerd\Dashboard\Dashboard;
use Noerd\Dashboard\DashboardCard;
use Noerd\Dashboard\DashboardSection;
use Noerd\Helpers\CurrencyHelper;

final class SalesDashboard extends Dashboard
{
    public function __construct(private readonly RevenueService $revenueService) {}

    public function sections(Request $request): array
    {
        return [
            DashboardSection::make('Overview', [
                DashboardCard::make('Revenue This Month')
                    ->icon('trending-up')
                    ->value(fn (): string => CurrencyHelper::format($this->revenueService->thisMonth()))
                    ->route('sales.invoices.index'),
            ]),
        ];
    }
}
```

The cards join the section of the YAML with the same title, below its cards. Any other title becomes a new section at the
end.

Pass the figure as a closure. It runs only when the card is shown, in the tenant of the person. A number is shown as a
whole number in the person's format. A string is shown as it is, so format an amount yourself, as above.

> **Warning:** `value()` checks no permission. If not everybody who opens the dashboard may see the figure, ask
> [`AccessHelper`](permissions.md) in the closure and return null.

| Method of `DashboardCard` | What it does |
|---|---|
| `make(string $title)` | A new card; the title is translated |
| `icon(string $icon)`, `image(string $url)` | A Lucide icon, or an image instead of it |
| `value(mixed $value)` | The figure: a number, a string or a closure |
| `count(string $resource, array $filters = [])` | A count like `count:` in the YAML |
| `route(string $name, array $arguments = [])` | Opens the page of a route |
| `modal(string $name, array $arguments = [])` | Opens the page of a route as a modal |
| `external(string $url)` | Opens an address outside the application in a new tab |
| `accent()`, `hideWhenEmpty()` | Like the keys of the YAML; `accent()` also takes a closure that decides |

## Adjusting the Page

You may delete the generated page: a generic one then draws the sections. Keep it to add something of your own. What you
put into `<NoerdDashboard>` stands above the sections:

```tsx
// resources/js/noerd/pages/sales/SalesDashboard.tsx
import NoerdDashboard from '@noerd/react/components/dashboard/NoerdDashboard'
import type { DashboardData } from '@noerd/react/components/dashboard/types'

export default function SalesDashboard({ dashboard, topCustomer }: { dashboard: DashboardData; topCustomer: string | null }) {
    return (
        <NoerdDashboard dashboard={dashboard}>
            {topCustomer && <p className="mb-6 text-sm">{topCustomer}</p>}
        </NoerdDashboard>
    )
}
```

Data of your own reaches the page through `props()` of the class:

```php
public function props(Request $request): array
{
    return ['topCustomer' => $this->revenueService->topCustomer()?->name];
}
```

A start page that is no collection of cards is a [custom page](custom-pages.md).

## YAML Keys

| Key | What it does |
|---|---|
| `title` | The title of the page |
| `apps`, `access` | Who may open the dashboard; `access` is `admin` or `members` |
| `channels` | `screen` |
| `modalPosition` | Where the page stands when it opens as a modal: `center` or `right` |
| `sections` | The sections, each with a `title` and a `text`, `actions` or `cards` |
| **A card** | |
| `title`, `icon` | The title (required) and a Lucide icon |
| `route`, `arguments` | The page the card opens |
| `in` | How it opens: `page` (the default), `modal` or `tab` |
| `url` | An address instead of a route |
| `count` | The figure: `resource` with `filters`, or `lookup` with `arguments` |
| `hideWhenEmpty` | Leaves the card out while its figure is missing or zero |
| `accent` | Sets the card off from the others |
| **A button** (`actions`) | |
| `label`, `icon` | The text (required) and a Lucide icon |
| `route`, `arguments`, `in`, `url` | As for a card; `in` is `modal` when left out |
| `style` | `primary` (the default) or `secondary` |

The class reads the YAML named after it. `protected ?string $yaml = 'sales::team-dashboard';` names another one, and
`title()` can be overridden when PHP decides on the title.
