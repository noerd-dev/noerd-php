# Authentication

noerd brings its own sign-in: a login page, "forgot password", a profile and the management of accounts. It works from the
moment you installed it, and it does not touch the login your application may already have.

Accounts are stored in the table `noerd_users`, and Laravel knows them through a guard of their own called `noerd`. To put
a page of your own behind this login, use the middleware group `noerd`:

```php
use App\Http\Controllers\PriceListController;

Route::middleware(['noerd', 'noerd.app:sales'])->group(function (): void {
    Route::get('sales/price-list', PriceListController::class)->name('sales.price-list');
});
```

Inside these routes `auth()->user()` is the signed-in person. Lists, forms and other screens of `Route::noerd()` need only
`noerd`, because their YAML says [who may use them](access.md#who-may-use-a-screen).

There is no registration page. An administrator creates accounts under **Setup → Users**, see
[Users & Memberships](users.md).

## Beside an Existing Login

Your application can keep its own accounts, for example customers in a `users` table with the guard `web`. noerd changes
neither `config/auth.php` nor the default guard:

- People of noerd sign in at `/noerd/login`, everybody else at your own login.
- The same browser can be signed in on both sides. Signing out of noerd leaves the other session alone.
- An account of your guard has no access to noerd, and the other way round.

If you use a package that finds the acting user through a list of guards, such as an activity log, add `noerd` to its list.
Otherwise it records the changes of noerd accounts without a name.

> **Warning:** Both sides store password reset tokens in `password_reset_tokens`, by e-mail address. If the same address
> exists on both sides, a new reset link on one side makes the pending link of the other side invalid. Give noerd a table
> of its own, as shown under [Changing the Guard](#changing-the-guard).

## Signing In: E-Mail Address or Username

By default people sign in with their e-mail address. If some of them have none, for example in a warehouse, switch to
usernames:

```php
// config/noerd.php
'features' => [
    'username_login' => true,
],
```

| | E-mail address (default) | Username |
|---|---|---|
| The login asks for | An e-mail address | A username |
| A new account needs | An e-mail address | A username, the e-mail address is optional |

You can switch later without locking anybody out. Every account has a username from the start. As long as people sign in
with their address, the username is that address in lowercase and follows every change of it.

A username is unique in the whole installation and does not distinguish upper and lower case. It has up to 255
characters: letters, digits and `.`, `_`, `@`, `+`, `-`, with a letter or digit at the start.

Keep two things in mind when you write code for such an installation:

- `$user->email` may be `null`. Show `$user->loginName()` where you want to name the account.
- An account without an address gets no mail. When an administrator creates one, noerd shows the first password once, to
  hand over. The person changes it in their profile. If they forget it, a super admin sets a new one.

## Protecting Your Own Routes

The group `noerd` contains Laravel's `web` group, so you do not need `web` or `auth` beside it. It sends guests to the login
of noerd, sets the language of the person and makes sure they still belong to the tenant they work in.

| Group | For |
|---|---|
| `noerd` | Pages for signed-in people |
| `noerd-guest` | Pages for people who are not signed in yet, such as the return address of a single sign-on |
| `noerd-auth` | Pages a signed-in person may open even if they belong to no tenant |

Add a middleware to narrow a route further:

| Middleware | Who gets through |
|---|---|
| `noerd.app:sales` | People who may use the app `SALES` in their tenant. The navigation then shows this app. With `noerd.app:sales,crm` one of the apps is enough. |
| `noerd.setup` | Administrators of the tenant, and super admins. The navigation shows the setup. |
| `noerd.action:approve_invoices` | People who may run this [named action](permissions.md#named-actions) |
| `noerd.no-impersonation` | Everybody, except an administrator who is [signed in as another person](users.md#impersonation-login-as-user) |
| `noerd.feature:multipleTenants` | Everybody, as long as the feature is on; otherwise 404. noerd knows `multipleTenants`, `accountDeletion` and `restApi`, and a module can add its own. |
| `noerd.profile` | Everybody. It only shows the navigation of the profile. |

noerd does not require a verified e-mail address. Laravel's `verified` does not change that: it lets every account of noerd
through.

## The NoerdAuth Helper

In a route of the group `noerd` you use `auth()->user()` or `$request->user()` as always. Code that may run elsewhere, such
as a global middleware or a route of your own login, asks for the noerd account explicitly:

```php
use Noerd\Helpers\NoerdAuth;

$user = NoerdAuth::user();   // Noerd\Models\NoerdUser or null
```

| Method | Returns |
|---|---|
| `NoerdAuth::user()` | The signed-in account, or `null` |
| `NoerdAuth::id()` | Its id, or `null` |
| `NoerdAuth::check()` | Whether somebody is signed in |
| `NoerdAuth::guard()` | Laravel's guard, for `login()`, `attempt()` and `logout()` |
| `NoerdAuth::guardName()` | `noerd`, for code that wants the name of the guard |
| `NoerdAuth::passwordLoginEnabled()` | Whether people sign in with a password |
| `NoerdAuth::usernameLoginEnabled()` | Whether they sign in with a username |
| `NoerdAuth::accountDeletionEnabled()` | Whether people may delete their own account |

## Routes & URL Prefix

Every page of noerd lives below `/noerd`, so nothing collides with the routes of your application. Change the prefix in
`config/noerd.php`:

```php
'routes' => [
    'prefix' => 'backend',
],
```

The login is then `/backend/login`. The names of the routes stay the same:

| Route | Address | Page |
|---|---|---|
| `noerd.login` | `/noerd/login` | The login |
| `noerd.logout` | `/noerd/logout` (POST) | Signs the person out |
| `noerd.password.request` | `/noerd/forgot-password` | Asks for a reset link |
| `noerd.password.reset` | `/noerd/reset-password/{token}` | Sets a new password |
| `noerd.apps` | `/noerd/apps` | The apps of the person |
| `noerd.setup` | `/noerd/setup` | The setup, for administrators |
| `noerd.profile` | `/noerd/profile` | The profile |
| `noerd.no-tenant` | `/noerd/no-tenant` | For an account that belongs to no tenant |

noerd registers no route named `login` or `dashboard` and no `/login`. Those stay free for your application.

To put a page of your own below the prefix, build the address with `RoutePrefix`:

```php
use Noerd\Helpers\RoutePrefix;

Route::middleware(['noerd', 'noerd.setup'])->prefix(RoutePrefix::path('setup'))->group(function (): void {
    Route::get('exchange-rates', ExchangeRatesController::class)->name('sales.exchange-rates');
});
```

After signing in, a person returns to the page they wanted to open. Without one they reach their apps. A user who can open
only a single app goes straight to it.

## Further Ways In and the Password Switch

noerd itself signs people in with a password. You can add another way, such as Google or Microsoft, and switch the password
off.

### Adding a Single Sign-On

Write the round trip to the provider yourself, for example with Laravel Socialite. Remember the person by the id the provider
gives them, in a table of your own. The e-mail address only finds the account the first time. When you know who the person is,
sign them in with the guard of noerd:

```php
use App\Models\GoogleIdentity;
use Laravel\Socialite\Facades\Socialite;
use Noerd\Helpers\NoerdAuth;
use Noerd\Models\NoerdUser;

class GoogleCallbackController
{
    public function __invoke(): RedirectResponse
    {
        $account = Socialite::driver('google')->user();

        abort_unless($account->user['email_verified'] ?? false, 403);

        $identity = GoogleIdentity::query()->firstWhere('google_id', $account->getId());
        $user = $identity?->user ?? NoerdUser::findByEmail($account->getEmail());

        abort_if($user === null || $user->signInRefusal() !== null, 403);

        // The account belongs to another person of this provider already.
        abort_if($identity === null && GoogleIdentity::query()->where('user_id', $user->id)->exists(), 403);

        GoogleIdentity::query()->firstOrCreate(['google_id' => $account->getId()], ['user_id' => $user->id]);

        NoerdAuth::guard()->login($user);

        return redirect()->intended(route('noerd.apps'));
    }
}
```

```php
Route::middleware('noerd-guest')->group(function (): void {
    Route::get('auth/google', GoogleRedirectController::class)->name('auth.google');
    Route::get('auth/google/callback', GoogleCallbackController::class)->name('auth.google.callback');
});
```

> **Warning:** Accept an e-mail address only if the provider has verified it. Otherwise somebody can enter a foreign
> address there and get into that account.

> **Warning:** Do not pass `remember: true` to `login()`. noerd would take a later visit for a sign-in at the provider, although
> it was never asked. Such a sign-in does not keep [assistants](mcp.md#when-a-connection-ends) connected.

`signInRefusal()` returns a reason if the account [must not sign in](users.md#accounts-that-never-sign-in), otherwise
`null`.

The button on the login page has two halves. In a service provider you hand over its data:

```php
use Noerd\Shell\ShellRegistry;

public function boot(): void
{
    $this->app->make(ShellRegistry::class)->login('google.button', fn (): array => [
        'url' => route('auth.google'),
    ]);
}
```

In the frontend you register a component under the same key. It gets the data as props:

```ts
// resources/js/noerd/app.tsx, before createNoerdApp()
import { noerd } from '@noerd/react/app'
import GoogleButton from './shell/GoogleButton'

noerd.shell.register('google.button', GoogleButton)
```

The button stands above the password form. Return `null` instead of the data to show nothing. With several entries the third
argument of `login()` sets the order, the lowest number first. In a module you register the component in its
`noerd-module.ts`, see [Top Bar & Shell](shell.md#other-places-in-the-shell).

### Signing In With a Password Yourself

An API for a mobile app checks a name and a password without the login page. Pass what the person entered as `login`. It
finds the account by e-mail address or username, whichever the installation uses:

```php
$valid = NoerdAuth::passwordLoginEnabled()
    && NoerdAuth::guard()->validate(['login' => $request->input('login'), 'password' => $request->input('password')]);
```

`NoerdUser::findForLogin($login)` returns the account with that name. If you use it without checking a password through the
guard, ask `signInRefusal()` as well. Limit the attempts on such a route, for example with
Laravel's `throttle` middleware. The login page of noerd allows five failed attempts per minute for one account from the
same IP address, and twenty per IP address over all accounts.

### Switching the Password Login Off

If everybody signs in through your provider, switch the password off:

```ini
NOERD_PASSWORD_LOGIN=false
```

The login page then shows only your buttons. The addresses for the password login and for resetting a password answer 404,
the profile has no password form, people cannot change their own e-mail address, and nobody can set a password for somebody else. A "remember me" cookie from before no
longer signs anybody in.

It is an environment variable so that you can keep the password on your own machine. If your provider fails, set it back to
`true`. `php artisan noerd:admin` creates an administrator on the console at any time.

## When a Password or an Address Changes

- **A new password** signs the account out everywhere else, connected [assistants](mcp.md) included. The session that
  changed it stays. A [REST token](rest-api.md#tokens) stays valid until you revoke it.
- **A new e-mail address** needs the current password and counts only once the person opened the link mailed to it. The old
  address gets a mail about the change. With the password login off, only a super admin changes it.

Every sign-in is recorded. The list of users shows the last one, and [`noerd:prune`](commands.md#noerdprune) deletes old
entries.

## Changing the Guard

noerd adds its guard while the application starts, and only where `config/auth.php` does not define it. So you can define a
part yourself. This gives the reset tokens a table of their own:

```php
// config/auth.php
'passwords' => [
    'noerd_users' => [
        'provider' => 'noerd_users',
        'table' => 'noerd_password_reset_tokens',
        'expire' => 60,
        'throttle' => 60,
    ],
],
```

Create the table with the columns of Laravel's `password_reset_tokens`. The other two keys and their defaults:

| Key | Default |
|---|---|
| `auth.guards.noerd` | `['driver' => 'session', 'provider' => 'noerd_users']` |
| `auth.providers.noerd_users` | `['driver' => 'noerd', 'model' => Noerd\Models\NoerdUser::class]` |

Keep the driver `noerd`: it is what finds an account by its username and refuses blocked ones. The model has to be
`NoerdUser` or a class that extends it.

## Testing

`actingAs()` signs a person in on the default guard of your application, which is not the one of noerd. Name the guard:

```php
$this->actingAs($user, 'noerd')->get('/sales/price-list')->assertOk();
```

`actingAsNoerdUserForApp('SALES')` creates a tenant with the app and a user in it, and signs the user in. To leave out the
name of the guard everywhere, set the default guard in your `tests/TestCase.php`:

```php
protected function setUp(): void
{
    parent::setUp();

    config(['auth.defaults.guard' => 'noerd']);
}
```

See [Testing](testing.md) for more.
