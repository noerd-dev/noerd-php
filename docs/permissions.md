# Permissions

What a person may do in a [tenant](tenants.md) is decided by their profile: an administrator manages the tenant, a user
works in it. For finer rules, such as "only the accounting department sees invoices", you define a Laravel gate.

You rarely check a permission yourself. Every read and every write of a [resource](resources.md) asks for it, on the screen
as well as over the REST API and MCP. You check it in code that goes past a resource, for example in a controller:

```php
use App\Models\Invoice;
use Noerd\Helpers\AccessHelper;

abort_unless(AccessHelper::canReadObject(Invoice::class), 403);
```

Whether a person sees a screen at all is a question before this one. See [Access & Channels](access.md).

## Profiles

Every membership of a person in a tenant has a profile. The same person can be an administrator in one tenant and a user in
another. noerd ships two:

| Profile | Stored as | May do |
|---|---|---|
| `Profile::Admin` | `ADMIN` | Everything, and the setup: users, apps, languages, system settings |
| `Profile::User` | `USER` | Everything in the apps of the tenant, but not the setup |

An administrator chooses the profile under **Setup → Users**. A member without a profile counts as a user. In code you
set it with the [membership](users.md#memberships-in-code).

noerd has no profile for a person who may only read, and no switches per app or type of record. A permissions module adds
them, or you define your own [gates](#authorization-gates).

To ask for an administrator in code:

```php
AccessHelper::isAdmin();   // the signed-in person, in the current tenant
```

The answer depends on the profile alone, also for a [super admin](users.md#super-admin-installation-admin).

> **Note:** Do not use `isAdmin()` to protect records. A gate may allow a user what you would refuse here. Ask for the
> ability instead, as described in the next section.

## Checking a Permission

`Noerd\Helpers\AccessHelper` has a method for every ability. Each one asks a gate of its own. If nobody defined that gate,
the profile decides.

| Method | The question | Gate | Constant |
|---|---|---|---|
| `canAccessApp('SALES')` | May the person open the app? | `noerd.access-app` | `APP_GATE` |
| `canReadObject(Invoice::class)` | See records of this type? | `noerd.object-read` | `OBJECT_READ_GATE` |
| `canWriteObject(Invoice::class)` | Change records? | `noerd.object-write` | `OBJECT_WRITE_GATE` |
| `canCreateObject(Invoice::class)` | Create records? | `noerd.object-create` | `OBJECT_CREATE_GATE` |
| `canDeleteObject(Invoice::class)` | Delete records? | `noerd.object-delete` | `OBJECT_DELETE_GATE` |
| `canPerformAction('approve_invoices')` | Run a [named action](#named-actions)? | `noerd.action` | `ACTION_GATE` |

Three more methods have no gate of their own:

| Method | The question |
|---|---|
| `canUseApp('SALES', 'CRM')` | Does the tenant have one of these apps, and may the person open it? Usually this is what you want to know, rather than `canAccessApp()`. |
| `canAccessTenant($tenantId)` | Is the person a member of this tenant? |
| `canPassGate('viewStockLevels')` | Does the person pass a gate you defined? Without a gate of that name the policy of `NoerdTenant` is asked. |

All of them answer for the signed-in person in the current tenant. Without a signed-in person, or outside of a tenant they
belong to, the answer is no.

### Checking for Another Person

A job, a console command or an API of your own has nobody signed in. Name the person and the tenant:

```php
if (AccessHelper::canReadObjectAs($user, $tenantId, Invoice::class)) {
    $user->notify(new InvoiceOverdue($invoice));
}
```

`canUseAppAs($user, $tenantId, 'SALES')`, `canPerformActionAs($user, $tenantId, 'approve_invoices')` and the methods for
writing, creating and deleting work the same way.

## Named Actions

Some permissions are about a step and not about a type of record: "approve invoices", "merge accounts". Give the step a
name and register it in a service provider:

```php
use Noerd\Services\ActionPermissionRegistryService;

public function boot(): void
{
    $this->app->make(ActionPermissionRegistryService::class)
        ->register('approve_invoices', 'Approve Invoices');
}
```

The key consists of lowercase letters, digits and underscores. Registering it lets a permissions module list the action
and grant it to people.

Then require it where the step runs. For an [action or a dialog](actions.md) that is one property:

```php
final class ApproveInvoice extends Action
{
    protected string $resource = InvoiceResource::class;

    protected ?string $requires = 'approve_invoices';

    // description() and handle()
}
```

People without the permission do not see the button, and no other channel runs the step for them. In other places:

| Where | How |
|---|---|
| A tool of a [custom page](custom-pages.md) | `#[Tool('Approves all open invoices.', requires: 'approve_invoices')]` |
| A route of your own | `->middleware('noerd.action:approve_invoices')` |
| Anywhere in code | `AccessHelper::canPerformAction('approve_invoices')` |

Without a gate, every user may run a named action, just like everything else.

## Authorization Gates

To decide more finely than the profiles do, define one of the gates from the table above. This one keeps invoices from
everybody outside the accounting department:

```php
use App\Models\AccountingTeamMember;
use App\Models\Invoice;
use Illuminate\Support\Facades\Gate;
use Noerd\Helpers\AccessHelper;
use Noerd\Models\NoerdUser;

public function boot(): void
{
    Gate::define(AccessHelper::OBJECT_READ_GATE, function (NoerdUser $user, string $modelClass): ?bool {
        if ($modelClass !== Invoice::class || $user->isAdmin()) {
            return null;
        }

        return AccountingTeamMember::query()->where('user_id', $user->id)->exists();
    });
}
```

From now on the list of invoices, the form, a dashboard figure and `list_invoices` over MCP are closed to everybody else.

A gate answers in one of three ways:

- `true` or `false` (or a `Response` of Laravel) decides, whatever the profile says.
- `null` means "no opinion", and the profile decides. Return it for everything your gate is not about.

> **Warning:** A gate that answers `false` also binds administrators. Let them through yourself, as the example does.

The second argument is the class of the model. `noerd.access-app` gets the name of the app in capitals (`SALES`) and
`noerd.action` the key of the action. The person is always the noerd account, even if your application has a
[login of its own](auth.md#beside-an-existing-login). A `Gate::before()` of your application applies to these gates as
usual once they are defined.

Each ability has its own gate. Hiding invoices with the read gate does not stop a person from creating one, so define the
others as well where it matters.

> **Note:** Laravel keeps one definition per gate, and the last one wins. Put all your rules for a gate into one closure,
> and do not define these gates next to a permissions module, which defines them itself.

### Further Profiles

A module can offer profiles of its own. Register the key and a label, and the profile appears in the form of a user:

```php
use Noerd\Services\ProfileRegistryService;

$this->app->make(ProfileRegistryService::class)->register('AUDITOR', 'Auditor');
```

The registration gives the profile only a name. What it may do comes from your gates: without one that answers `true`, a
person with this profile may do nothing at all. The same happens when the module is removed later, so nobody gains access
by accident.

In the gate you read the profile of the person in the current tenant with `$user->currentProfileKey()`:

```php
foreach ([AccessHelper::APP_GATE, AccessHelper::OBJECT_READ_GATE] as $gate) {
    Gate::define($gate, function (NoerdUser $user, string $argument): ?bool {
        return $user->currentProfileKey() === 'AUDITOR' ? true : null;
    });
}
```

An auditor now opens every app and reads everything, but changes nothing.

The registry also answers `options()` (every key with its label), `has($key)` and `get($key)` (the label, or `null`).

## Guarding Your Own Queries

A query you write yourself asks nobody:

```php
$openTotal = Invoice::query()->where('status', 'open')->sum('total');
```

The [tenant](tenants.md) is applied, the permission is not. A person who may not read invoices would still see this figure
in a report. Add a trait to the model to change that:

```php
use Illuminate\Database\Eloquent\Model;
use Noerd\Traits\GuardedByObjectPermission;
use Noerd\Traits\NoerdModel;

class Invoice extends Model
{
    use GuardedByObjectPermission;
    use NoerdModel;

    protected $guarded = [];
}
```

Now every query on the model finds nothing while the signed-in person may not read it, sums and relations included. Code
without a signed-in person, such as a job, is not affected.

Where the application needs the records regardless of who is signed in, lift the guard for one query:

```php
$numberIsTaken = Invoice::withoutGlobalScope(Invoice::OBJECT_READ_GUARD_SCOPE)
    ->where('number', $number)
    ->exists();
```

## What Is Checked Where

| Part | noerd checks | You check |
|---|---|---|
| List, form, REST API, MCP, agents | Reading, creating, changing and deleting. Buttons a person may not use are not shown. | Nothing |
| Values sent by a client | Only fields the form shows and does not mark `readOnly` are written | Nothing |
| [Action, dialog](actions.md) | The permission named by `$permission` (changing the record, if you name none) and `$requires` | Whatever `handle()` changes besides the record |
| [Custom page](custom-pages.md) | `apps:` and `access:` of its YAML. A tool that writes needs the write permission of the record, or `requires:`. | What `props()` returns |
| [Settings](settings-page.md) | Reading and changing the settings model | Nothing |
| [Dashboard](dashboards.md) | Figures counted from a resource | Figures from your own queries |
| A controller or route of your own | Only its middleware | Everything else |

A modal is the page of a route shown above another one, so it passes the same checks as the page itself.

If one type of record needs a rule of its own, override `objectPermitted()` in its resource class, see
[Resources](resources.md).

In a test, `allowOnlyReading()` refuses every write, so you can prove that a page holds without the permission. See
[Testing](testing.md).
