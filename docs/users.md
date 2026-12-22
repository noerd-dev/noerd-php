# Users & Memberships

An account belongs to a person. A membership lets that account work in a [tenant](tenants.md), with a profile that says
what the person may do there.

One person has one account in the whole installation, however many tenants they work in. When they leave a tenant, only the
membership ends:

```php
use Noerd\Enums\Profile;
use Noerd\Models\NoerdUser;

$user = NoerdUser::create([
    'name' => 'Jane Doe',
    'email' => 'jane@example.com',
    'password' => $password,
]);

$tenant->addMember($user, Profile::User->value);
```

Usually nobody writes this code. Administrators manage people under **Setup → Users**. How people sign in is described
under [Authentication](auth.md), and what a profile allows under [Permissions](permissions.md).

## Accounts and Memberships

An administrator adds a person by e-mail address, or by username if the installation
[uses usernames](auth.md#signing-in-e-mail-address-or-username):

- If nobody has this address yet, noerd creates the account and mails a link to set the password.
- If the account exists, it becomes a member at once and the person gets a mail. Their name and password stay as they are.
- If the person is a member of the tenant already, adding them is refused. Change the profile in their account.

An administrator of a tenant decides about memberships, not about accounts. Accounts are up to the person and the
[super admin](#super-admin-installation-admin):

| | Administrator of a tenant | Super admin |
|---|---|---|
| See accounts | The members of the tenants they administer, without super admins | All |
| Add a person, change the profile, remove them | In the tenants they administer | Also in the selected tenant and in every tenant the account belongs to |
| Change name, e-mail address or username | No | Yes |
| Set a password | No | Yes, but not their own |
| Delete the account | No | Yes, but not the one of a super admin |
| [Sign in as the person](#impersonation-login-as-user) | Members of the selected tenant | Members of any tenant |

Nobody can remove their own access, and the last administrator of a tenant cannot be removed or given another profile.

An account without any membership stays in the database. It can be added again at any time, and a super admin finds it with
the filter **Without tenant** (**Without access** in an installation with a single tenant). With a single tenant its form shows
**No access** as the profile. Choosing a profile gives the access back, saving anything else does not.

## Memberships in Code

The methods of the tenant write a membership. An import or an onboarding of your own uses them as well:

```php
use Noerd\Enums\Profile;

$tenant->addMember($user, Profile::User->value);
$tenant->setMemberProfile($user, Profile::Admin->value);
$tenant->removeMember($user);
```

| Method | Returns `false` if |
|---|---|
| `addMember($user, $profileKey)` | the account is a member already; its profile stays |
| `setMemberProfile($user, $profileKey)` | the account is no member |
| `removeMember($user)` | the account is no member |

The profile is `ADMIN`, `USER`, a [profile of a module](permissions.md#further-profiles) or `null` for none. An unknown one
throws an `InvalidArgumentException`.

Do not use `attach()` and `detach()` on the relation. The methods also keep the selected tenant of the person right and tell
other parts of the application about a membership that ended.

> **Warning:** The methods do not protect the last administrator. Ask `$tenant->wouldLoseLastAdmin($user, $profileKey)`
> first if your code removes people or changes profiles. Without a profile the question is about removing them.

To find out where a person works:

| Method | Returns |
|---|---|
| `$user->accessibleTenants()` | The tenants they are a member of |
| `$user->administeredTenants()` | The tenants they administer |
| `$user->canAccessTenant($tenantId)` | Whether they are a member of this one |
| `$user->currentProfileKey($tenantId)` | Their profile there; without an argument in the current tenant |
| `$user->isAdmin($tenantId)` | Whether they administer it; without an argument the current tenant |
| `$user->isSuperAdmin()` | Whether they are a super admin |

### When a Membership Ends

If you grant a person something inside a tenant, for example a place in a team, take it back when they leave. Otherwise
they have it again after a new start. Listen to `TenantMemberRemoved`:

```php
use App\Models\AccountingTeamMember;
use Illuminate\Support\Facades\Event;
use Noerd\Events\TenantMemberRemoved;

Event::listen(function (TenantMemberRemoved $event): void {
    AccountingTeamMember::query()->where('user_id', $event->userId)->delete();
});
```

The listener runs in the tenant the person left, so the query touches only its records. The id of the tenant is in
`$event->tenantId`.

## One's Own Account

Everybody changes their own name, e-mail address and password in their profile. A new address or password needs the current
password. That is why administrators and super admins cannot change their own sign-in under **Setup → Users**. A username is
changed by another super admin.

noerd mails a link to a new e-mail address. The address counts only once the person opens the link while signed in. So nobody
can claim the address of somebody else and get the access meant for them. The link works for an hour, and the old address
gets a mail about the change. Your application has to be able to send mail for this.

If the [password login is off](auth.md#switching-the-password-login-off), the address is locked in the profile. Only a super
admin changes it, and never their own.

People can delete their own account in the profile. They confirm it with their password, or with their sign-in name if they
have no password. The only administrator of a tenant has to name another one first. To switch this off:

```php
// config/noerd.php
'features' => [
    'account_deletion' => false,
],
```

## Super Admin (Installation Admin)

A profile counts in one tenant. Somebody has to look after the installation as a whole: that is the super admin. They
manage every account and every tenant.

A super admin does not see the data of all tenants. In a tenant they need a membership like everybody else, and its profile
decides what they may do. `$user->isAdmin()` is therefore `false` for a super admin who is not an administrator of the
tenant, and pages with `access: admin` stay closed there. Only the middleware `noerd.setup`, for controllers of your own, also
lets super admins through.

`noerd:install` makes the first account a super admin. Further ones are named on the console only, so nobody can promote
themselves in the browser:

```bash
php artisan noerd:admin jane@example.com --super-admin
php artisan noerd:admin jane@example.com --revoke-super-admin
```

> **Note:** The first command also makes Jane an administrator of every tenant she belongs to. If she belongs to none, she
> joins all of them.

The last super admin can be withdrawn only with `--force`. See [Commands](commands.md) for the other options.

An entry with `access: superAdmin` in a [navigation](navigation.md) is visible to super admins only. This hides the link,
it does not protect the page. In code you ask `AccessHelper::isSuperAdmin()`.

## Impersonation ("Login as User")

To see what a person sees, an administrator signs in as them: **Setup → Users**, **Login as user** in the menu of the row. A
bar at the top shows whose account it is and leads back.

- It works in the selected tenant, of which the person must be a member. A super admin can also sign in as somebody from
  another tenant and then works in a tenant of that person.
- The administrator sees only this one tenant, even if the person belongs to more.
- Nobody can sign in as a super admin.
- Password and e-mail address stay safe, because changing them needs the person themselves. The account cannot be
  deleted.
- The way back leads to the own account, in the tenant the administrator came from. If their password or their rights
  changed in the meantime, they have to sign in again.

To switch it off for the installation, set `noerd.features.impersonation` to `false`.

> **Warning:** A route that hands out lasting access, such as an API token, must refuse an administrator who is signed in as
> somebody else. Otherwise they keep the access of that person. Add the middleware `noerd.no-impersonation` to it.

```php
Route::post('sales/tokens', StoreTokenController::class)
    ->middleware(['noerd', 'noerd.app:sales', 'noerd.no-impersonation'])
    ->name('sales.tokens.store');
```

## Accounts That Never Sign In

Some accounts must not sign in: the account of an [AI agent](agents.md), or one your application blocked. Register the
reason in a service provider:

```php
use App\Models\BlockedAccount;
use Noerd\Models\NoerdUser;
use Noerd\Services\SignInBlockerRegistryService;

public function boot(): void
{
    $this->app->make(SignInBlockerRegistryService::class)->register(
        'sales.blocked_accounts',
        fn (NoerdUser $user): ?string => BlockedAccount::query()->where('user_id', $user->id)->exists()
            ? __('This account is blocked.')
            : null,
    );
}
```

A text blocks the account, `null` lets it in. noerd asks on every way in: the login, a "remember me" cookie, a session that
is still open, a password reset, an impersonation and a [REST token](rest-api.md#tokens). A person who is signed in is
therefore out with their next click.

If you add a [way to sign in](auth.md#further-ways-in-and-the-password-switch) yourself, ask `$user->signInRefusal()` there.

> **Note:** At the login no tenant is known yet. Ask a table without tenants here, or use `acrossTenants()`. A blocker that
> fails with an error keeps the person out.
