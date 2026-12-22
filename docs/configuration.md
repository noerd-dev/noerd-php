# Configuration

noerd has two kinds of configuration. The settings of the installation stand in `config/noerd.php`, and this page lists all
of them. The screens stand in YAML files below `app-configs/`, and each of them is described with the screen it draws.

## The Config File

`noerd:install` publishes `config/noerd.php`. From then on it is your file. An update never overwrites it, but
`php artisan noerd:update` names the keys that are new or no longer used.

Most values are fixed in the file, so that every server behaves the same way. Five of them may differ from server to server,
and you set them in `.env`:

| Variable | Default | What it decides |
|---|---|---|
| `NOERD_TENANTS` | `false` | Whether the screens show [tenants](tenants.md#one-tenant-now-several-later) |
| `NOERD_PASSWORD_LOGIN` | `true` | Whether people [sign in with a password](auth.md#further-ways-in-and-the-password-switch) |
| `NOERD_REST_ENABLED` | `true` | Whether the [REST API](rest-api.md#switching-it-off) answers |
| `NOERD_TEMPORARY_DISK` | empty | The disk for [uploads](deployment.md#files-shared-between-servers) that wait for a save |
| `NOERD_THEME` | `default` | The [theme](themes.md) of the forms |

## All Settings

**Addresses and sign-in**

| Key | Default | What it decides |
|---|---|---|
| `routes.prefix` | `noerd` | The address of the login, the apps page, the profile and the setup |
| `features.password_login` | `NOERD_PASSWORD_LOGIN` | Off: people sign in only through [another way](auth.md#further-ways-in-and-the-password-switch) |
| `features.username_login` | `false` | On: people sign in with a [username](auth.md#signing-in-e-mail-address-or-username) instead of their e-mail address |
| `features.impersonation` | `true` | Whether an administrator may [sign in as another user](users.md) |
| `features.account_deletion` | `true` | Whether people may delete their own account |
| `tenants.enabled` | `NOERD_TENANTS` | Whether the screens show tenants and new ones may be created |

**Look**

| Key | Default | What it decides |
|---|---|---|
| `appearance.theme` | `NOERD_THEME` | The [theme](themes.md) of the forms |
| `appearance.logo`, `appearance.favicon` | empty | The images of the [brand](brand.md#branding-assets) |
| `appearance.auth_background_image`, `appearance.auth_background_video` | empty | What the sign-in page shows beside the form |
| `appearance.brand` | the preset `default` | The [colors](brand.md) |
| `sidebar.hide_app_bar` | `false` | On: the column with the apps is hidden |
| `sidebar.apps_width`, `sidebar.navigation_width` | `5rem`, `17.5rem` | The widths of the [sidebar](brand.md#sidebar-dimensions) |
| `lists.open_record.as` | `edit` | What a click on a row opens: the form (`edit`) or the record to read (`show`) |
| `lists.open_record.in` | `modal` | Where it opens: above the list (`modal`) or as a page (`page`) |
| `keyboard_shortcuts.*` | `s`, `n`, `ctrl+enter`, `ctrl+backspace` | The [keyboard shortcuts](keyboard-shortcuts.md) |

**Formats**

| Key | Default | What it decides |
|---|---|---|
| `currency.default` | `EUR` | The currency of a tenant that chose none |
| `currency.available` | six currencies | The [currencies](formatting.md#further-currencies) a tenant may choose, code and English name |
| `format.csv_delimiter` | `;` | The separator of columns in exported CSV files |

**REST API, MCP and agents**

| Key | Default | What it decides |
|---|---|---|
| `resources.api.enabled` | `NOERD_REST_ENABLED` | Off: the whole REST API answers 404 |
| `resources.api.prefix` | `api/resources` | The address of the REST API |
| `resources.channels.{channel}.max_per_page` | `200` screen, `100` api, `50` mcp, `50` agent | The largest page of a list |
| `resources.channels.{channel}.rate_limit` | none screen, `120` api, `60` mcp, `120` agent | Requests per minute of one person in one tenant; `null` for no limit |
| `resources.channels.api.rate_limit_per_ip` | `3000` | Requests per minute of one IP address to the REST API |

**Files and generators**

| Key | Default | What it decides |
|---|---|---|
| `files.temporary_disk` | `NOERD_TEMPORARY_DISK` | The private disk for uploads and downloads between two requests |
| `collections.setup_yaml_path` | `app-configs/setup/collections` | The folder of the [setup collections](setup-collections.md) |
| `generators.search_modules` | `false` | On: the generators ask for a module and write into it |
| `generators.modules_path` | `app-modules` | The folder of the local modules |

**Security**

| Key | Default | What it decides |
|---|---|---|
| `security_headers.*` | four headers | The headers sent with every page of noerd. An empty value sends none, for example to show noerd in a frame of another site |
| `secret_names.extra` | `[]` | Further names of columns whose values never leave the server, besides `password`, `token`, `api_key` and similar ones |
| `secret_names.except` | `[]` | Names that look like a secret and are none |

Packages bring files of their own: `config/noerd-mcp.php` for [MCP](mcp.md#settings-of-the-endpoint) and
`config/noerd-agents.php` for [AI agents](agents.md#logs-costs-and-budget).

## Help While You Write YAML

`php artisan noerd:schema` writes a JSON Schema for every kind of YAML into `app-configs/.schema/`. It knows the field types
and choices of your installation. An editor that reads JSON Schema then completes the keys and marks a wrong one.

`php artisan noerd:lint` checks all YAML files on the console: unknown keys, fields, routes and actions. Run it in your CI.
