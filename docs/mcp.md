# MCP

MCP, the Model Context Protocol, is how an assistant such as Claude or ChatGPT works in another application. With
`noerd/mcp-php` a person connects their assistant to your installation and works in it by conversation: "Which
employees are on leave next week?", "Enter two days of vacation for Anna from Monday."

You write nothing for it. The assistant reads and writes the [resources](resources.md) the screens show, through the
same `ResourceGateway`:

- It acts as the person who connected it, with their [permissions](permissions.md) and in their tenant.
- It sees and changes the fields the YAML of a list or a form shows, under the same rules (`required`, `readOnly`, …).
- It runs the same [actions, dialogs and lookups](actions.md) a person finds as buttons.

What it may reach is decided in the YAML of every screen: one line opens the screen for MCP.

## Installing the endpoint

In a project with noerd installed:

```bash
composer require noerd/mcp-php
php artisan noerd:install-mcp
```

Accept the migration and the frontend build when the command asks: the page on which a person allows an assistant comes
with the package, so nobody can connect before `npm run build` ran. The command creates the tables and the keys of the
sign-in (OAuth, through Laravel Passport). Do not run `passport:install`.

On a server, three things are yours:

- **Keep the keys.** `storage/oauth-private.key` and `storage/oauth-public.key` belong into the shared storage of the
  deployment, or their content into `PASSPORT_PRIVATE_KEY` and `PASSPORT_PUBLIC_KEY`. New keys end every connection.
- **Prune the access log.** Schedule the command that deletes old entries:

  ```php
  // routes/console.php
  Schedule::command('noerd-mcp:prune-requests')->daily();
  ```

- **Use HTTPS on a public address.** A hosted assistant cannot reach an application on your own machine.

## Connecting an assistant

The address is the same for everybody:

```
https://your-app.example/mcp
```

1. Add it in the assistant as a connector (in Claude: Settings → Connectors).
2. Sign in to your application, in the window the assistant opens.
3. Allow the access.

Every person finds the address and their connected assistants in their profile under **My MCP Connectors**, where they
can disconnect one.

![The address of the endpoint and the connected assistants in the profile](https://noerd.dev/assets/mcp-connectors.png)

### When a connection ends

An assistant renews its connection on its own. It has to connect again when the person

- disconnects it in the profile or changes their password,
- loses their last membership, or their account is deleted,
- has not signed in to your application for 30 days (`oauth.max_days_since_sign_in`).

The last point matters with a single sign-on: a person blocked only at the provider can no longer sign in, but noerd is not
told. Their assistants stop when the time is over, at most `oauth.access_token_minutes` later. **To stop them at once, remove
the person from the tenant.** Shorten the time if 30 days are too long for you. The history of the sign-ins has to be kept
longer than that, see [`noerd:prune`](commands.md#noerdprune).

A [blocked account](users.md#accounts-that-never-sign-in) is refused as long as the reason stands.

## Opening a screen for MCP

The `channels:` of a YAML say where a screen exists, and `mcp` is one of them:

```yaml
# lists/employees-list.yml
apps:
  - HR
channels:
  - screen
  - mcp
```

This opens the list. The form opens for itself, in `details/employee-detail.yml`, and so do a dialog, a settings page
and a custom page. New lists, forms and settings pages are open for MCP from the start; take the line out to close one.
New dialogs and custom pages are closed until you add it. See
[Where a screen exists](access.md#where-a-screen-exists) for what a missing channel means, and for a step that should
run on fewer channels than its screen.

Two lines help an assistant more than anything else. `about:` of the list YAML says in a sentence what the records
are, and the `description()` of an action says what it does:

```yaml
about: Employees of the company. The status changes only through an offboarding.
```

## The tools

The endpoint builds its tools from the open screens. For the resource `employee`:

| Tool | Exists while | What it does |
|---|---|---|
| `describe_employees` | the list or the form is open | The fields, their types and rules |
| `list_employees` | the list is open | Searches, filters and sorts as the list does |
| `get_employee` | the form is open | Reads one record |
| `create_employee`, `update_employee`, `delete_employee` | the form is open | Writes through the same rules as the form; create and update ask only for the fields it does not lock |
| `list_employee_options` | a field has options | The choices of a field, for example the departments |
| `preview_employee` | the resource has `reactions()` | What the form would fill in after a change, without saving |

A filter, field or input that does not exist is refused, with the names that do. The assistant can then correct itself instead of
taking a list of all records for the answer.

Besides the records there are:

- **One tool per action, dialog and lookup** a screen names, by its name in snake_case: `review_absence`,
  `run_offboarding`. A step no screen names is no tool.
- **Settings**: `describe_settings`, `get_settings` and `update_settings`, for every
  [settings page](settings-page.md#settings-on-other-channels) whose YAML opens MCP.
- **Custom pages**: every `#[Tool]` method as `{key}_{tool}`, see [Custom Pages](custom-pages.md#its-tools).

An installation quickly has hundreds of them. The assistant therefore finds them in a catalog: `search_tools` looks a
tool up, `execute_tools` runs it.

## Sign-in, tenants and permissions

An assistant has no account of its own. It acts as the person who allowed it, and the gateway asks for that person
before every call. What they may not do on the screen, they may not do over MCP.

In an installation with [several tenants](tenants.md#one-tenant-now-several-later) the assistant works in the tenant the
person has selected in the application. `list_tenants` names their tenants, and `switch_tenant` changes to another; the
application follows on its next page. A super admin reaches only the tenants they are a member of, not every one.

A permissions module can narrow this per person: no MCP, read only or read and write.

Administrators see every access in the setup under **MCP Access Log**: the person, the assistant, the tool, its
arguments, the result and the duration. Passwords, tokens and other secrets are stored as `[redacted]`.

## Tools of your own

Most of what an assistant should do beyond the records is an [action or a dialog](actions.md), since it then exists on
the screen too. A tool only an assistant needs is written with [Laravel MCP](https://laravel.com/docs/mcp) and belongs
to a server of the module:

```php
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('Sales')]
#[Instructions('Manages the customers of the company. Look a customer up before you create one.')]
final class SalesServer extends Server
{
    protected array $tools = [
        FindDuplicatesTool::class,
    ];
}
```

The service provider registers the server, and the one endpoint offers its tools to everybody who may use the app:

```php
use Noerd\Mcp\Services\McpServerRegistryService;

protected function bootModule(): void
{
    if (class_exists(McpServerRegistryService::class)) {
        app(McpServerRegistryService::class)->register(
            key: 'sales',
            serverClass: SalesServer::class,
            apps: 'SALES',
            label: 'Sales',
            description: 'Finds and changes the customers of the company.',
        );
    }
}
```

The instructions reach the assistant together with the tools, so a server without any tool is useful as well: it explains
how the tools of the records belong together. A tool uses the trait `Noerd\Mcp\Tools\Concerns\ActsForNoerdUser` for
the tenant, the permission checks (`mayRead()`, `mayWrite()`, …) and the answer.

## Checking what is offered

```bash
php artisan noerd:channels --channel=mcp -v
php artisan noerd:channels --channel=mcp --user=anna@example.com
```

The first command names every tool of the installation, the second only what one person may use. See
[What a channel offers](access.md#what-a-channel-offers-noerdchannels).

## Settings of the endpoint

`noerd:install-mcp` publishes `config/noerd-mcp.php`:

| Key | Default | What it decides |
|---|---|---|
| `enabled` | `NOERD_MCP_ENABLED`, `true` | Off: the endpoint, the sign-in and the pages of MCP answer 404; what was stored stays |
| `log.retention_days` | `90` | How long the access log is kept |
| `log.max_argument_bytes` | `4000` | Longer arguments are stored cut |
| `oauth.redirect_domains` | Claude, ChatGPT, `localhost` | The assistants that may sign in; add the domain of another one, `*` for any. It also counts beside a published `config/mcp.php` that allows every domain |
| `oauth.throttle` | `10,1` | How often a client may register per minute |
| `oauth.access_token_minutes`, `oauth.refresh_token_days` | `60`, `30` | How long a token lasts before the assistant renews it, and how long an unused connection can still be renewed |
| `oauth.max_days_since_sign_in` | `30` | After how many days without a sign-in of the person a connection ends; `null` for no limit |
| `endpoint.rate_limit`, `endpoint.rate_limit_per_ip` | `300`, `3000` | Requests per minute |

How many calls one person may make per minute, and how many records a list answers, stands in `resources.channels.mcp` of `config/noerd.php`
(see [Configuration](configuration.md#all-settings)).
