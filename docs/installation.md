# Installation

noerd installs into a new or an existing Laravel application. Two commands create the tables, the first administrator and
the frontend.

![The apps of a noerd installation](https://noerd.dev/assets/apps.png)

## Requirements

- PHP 8.5 or later with the extensions `intl` and `mbstring`
- Laravel 13
- MySQL, MariaDB or SQLite
- Node.js `^20.19` or `>=22.12` with npm
- A current browser: Chrome or Edge 114, Safari 17, Firefox 125 or later

The frontend uses Inertia 3, React 19, Tailwind CSS 4 and Vite 8. The installer adds these packages to your project.

## Installing noerd

```bash
composer require noerd/framework
php artisan noerd:install
```

The command asks four questions:

1. **Does this project use modules?** Answer no if you are not sure. Your apps then live in the project itself. A
   [module](creating-modules.md) is a Composer package you can use in several projects. You can change the answer later with
   `generators.search_modules` in `config/noerd.php`.
2. **Run the migrations now?** The next step needs the tables.
3. **Create an admin user?** The name, e-mail address and password of the first person. They may administer the whole
   installation.
4. **Install the npm packages and build the frontend?** No page opens before this has run once.

You can skip a step and catch up on it later:

| Skipped | Run later |
|---|---|
| Migrations | `php artisan migrate`, then `php artisan noerd:install` again |
| Admin user | `php artisan noerd:admin --super-admin` |
| Frontend | `php artisan noerd:install` again, or `npm install && npm run build` |

Files that exist already are not overwritten without asking.

## Signing In

Open `/noerd/apps` in your browser and sign in with the admin user. The page is still empty. Continue with
[Create an App](make-app.md).

While you develop, run `npm run dev` next to your web server, or `npm run build` after a change of a page. Changes in a YAML
file need neither.

## In an Existing Application

noerd stays out of the way of what is already there:

- **Login.** It brings a guard and a table of users of its own (`noerd`, `noerd_users`). Your `config/auth.php` is not
  changed. See [Authentication](auth.md).
- **Routes.** Every page lives below `/noerd`, and every route name starts with `noerd.`. Change the address with
  `routes.prefix` in `config/noerd.php`. The routes of your own apps carry the addresses you give them.
- **Tables.** They all start with `noerd_`.
- **Frontend.** noerd has its own entry files and leaves yours alone. It adds itself to your Vite config. See
  [Frontend](frontend.md).
- **Error pages.** An error on a page of noerd is shown in its layout, every other error as before.

> **Note:** If you register a `respond()` callback for exceptions, do it in `bootstrap/app.php`. noerd then shows its own error
> pages in its own area and calls yours everywhere else.

## Without Questions

In a script or a container, pass the answers as options:

```bash
php artisan noerd:install --no-interaction --migrate --build
php artisan noerd:admin --super-admin --name="Jane Doe" --email=jane@example.com --password=secret-password
```

| Option | What it does |
|---|---|
| `--migrate` | Runs the migrations |
| `--build` | Installs the npm packages and builds the frontend |
| `--modules` | The project uses modules |
| `--force` | Overwrites existing files |

## One Company or Several

An installation starts with one [tenant](tenants.md), the company that works in it. It exists in the background, and no
screen mentions it. When a second company, branch or customer joins, switch tenants on:

```env
NOERD_TENANTS=true
```

Nothing else changes, because every record belongs to a tenant from the first day. See
[One tenant now, several later](tenants.md#one-tenant-now-several-later).

## Updating

```bash
composer update noerd/framework
php artisan migrate
php artisan noerd:update
npm install && npm run build
```

`noerd:update` brings the published files up to date and asks before it overwrites one. It never changes your
`config/noerd.php`, but names new and obsolete keys. If you use modules, run `php artisan noerd:update-all` instead: it updates
the core and every module. See [Deployment](deployment.md) for the steps on a server.

## The Tables of noerd

| Table | What it holds |
|---|---|
| `noerd_users`, `noerd_user_settings` | The accounts, and the language and formats each person chose |
| `noerd_tenants`, `noerd_tenant_user` | The tenants, and who belongs to which one with which profile |
| `noerd_apps`, `noerd_tenant_app` | The apps, and which tenant uses them |
| `noerd_settings` | The system settings of a tenant, such as currency and language |
| `noerd_languages` | The languages of a tenant |
| `noerd_collections`, `noerd_collection_entries` | The [setup collections](setup-collections.md) |
| `noerd_logins` | The sign-ins |

The migrations run from the package, so there is nothing to publish. The model of a table carries its name:
`Noerd\Models\NoerdTenant` for `noerd_tenants`. Links to reset a password use Laravel's own table `password_reset_tokens`.
