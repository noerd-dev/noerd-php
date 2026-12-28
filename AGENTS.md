# AGENTS.md — contributing to noerd/framework

This file is for humans and AI agents working **inside this repository** (the noerd core package
for Inertia, `noerd/framework`). The rules for *building with* noerd — resources, list and detail pages,
modals, modules, tests in a host project — are shipped as a Laravel Boost guideline in
`resources/boost/guidelines/core.blade.php` (plus the Boost skills in `resources/boost/skills/`)
and are NOT repeated here. Read that guideline first; it applies to code in this repository as well.

## What this repository is

- A Laravel package: resources (`src/Resources/` — the resource classes, their contract and the
  `ResourceGateway` every channel goes through), the list and detail pages of a resource
  (`Http\Controllers\ResourceController`, final, its helpers `Http\ResourceListing` / `Http\ResourceForm` and the
  presenters in `src/Presenters/`), frames (modals),
  themes, navigation and shell, tenant apps, settings, the REST API of resources and the
  install/update commands. It conflicts with `noerd/noerd`.
- PHP classes: `src/Services/` does something or keeps state (registries, `TenantContextService`,
  `RequestStateService`), `src/Helpers/` holds static classes only, `src/Data/` objects that carry values.
  There is no `Support` folder (`tests/Unit/HelpersAreStaticTest.php`).
- The frontend is the npm package `@noerd/react`, a repository of its own: this package sends data only — page
  names, element names, theme names — never a file of the frontend or a CSS class. Its only views are
  the Inertia root view (`resources/views/app.blade.php`) and the error pages.
- It is consumed either from Packagist (`vendor/noerd/framework`) or as a git submodule at
  `app-modules/noerd` with a Composer path repository (symlinked).
- `docs/` is the single source of the documentation of this package — current state only, no
  upgrade guides, no version history.
- Released under the MIT license (`LICENSE`). Keep the file in the Packagist archive —
  `.gitattributes` `export-ignore`s development-only paths, never `LICENSE`.
- Every test lives in a subdirectory of `tests/` (`Feature`, `Http`, `Unit`,
  `Commands`, `Helpers`, `Middleware`). The shipped test API is `src/Testing/` (namespace
  `Noerd\Testing\`): `TestCase`, `ModuleTestCase`, `HelperLoader`, `helpers.php` and
  `Concerns\CreatesSetupUser`. Nothing in it may depend on a file under `tests/`, which is
  export-ignored as a whole and autoloaded only through `autoload-dev` (`Noerd\Tests\`) — a module
  never references it. This file and `CLAUDE.md` are export-ignored as well.

## Workflow

- **Never commit or push directly to `main`.** Create a feature branch, push it and open a pull
  request against `main`; squash-merge once the required checks are green.
- **Release:** the tag is the version; `composer.json` has no `"version"` field. Date the entry in
  `CHANGELOG.md`, for a new minor raise `extra.branch-alias` and `@noerd/react` in
  `Helpers\HostFrontend`, tag the merged commit and publish the GitHub release.
- **Composer constraints:** when a framework constraint is tightened or loosened, check every
  package of the ecosystem that depends on it (the modules) — Composer silently falls back to the
  newest tag that still satisfies the host. Raise the minimum along with the change.
- **A pushed tag is immutable — never move it.** Packagist indexes a version once and keeps the
  commit it saw first; anything that has to reach users goes into the next patch release.
- Commit messages: one concise sentence describing the change. No generated-by footers, no
  co-author lines.
- Do not change dependencies (`composer.json` `require`) without explicit agreement.

## Tests

- Tests are Pest tests under `tests/`. Every change needs a test; run the smallest relevant subset.
- Pages are tested over HTTP (`tests/Http/`): `assertInertia()` for a full page, the headers
  `X-Noerd-Frame: modal`, `Accept: application/json` and `X-Requested-With: XMLHttpRequest` for a write
  from a frame (JSON: `redirect`, `flash`), `X-Inertia` + `X-Noerd-Frame` for a page read into one.
  Resources are tested through the gateway with synthetic types and layouts
  (`tests/Feature/ResourceGatewayTest.php`).
- **Standalone run (package root):** `composer install` then `vendor/bin/pest` (or
  `vendor/bin/pest tests/Feature/SomeTest.php`). The suite runs on Orchestra Testbench with sqlite
  `:memory:` (`NOERD_TESTBENCH_DB`, see `phpunit.xml`); `Noerd\Testing\TestCase` (extended by the
  suite's `Noerd\Tests\TestCase`) links the package into the testbench skeleton and publishes its
  `app-configs`, mirroring `noerd:install`.
- **Tables of made-up models** (`zz_…`) belong into `tests/database/migrations/`, never into a
  `Schema::create()` of a test: MySQL ends the transaction of `RefreshDatabase` there, and the next
  test rebuilds the whole database.
- **On MySQL**, as in CI: `NOERD_TESTBENCH_DB=mysql DB_HOST=… DB_DATABASE=testbench vendor/bin/pest --parallel`;
  every process gets a database of its own (`testbench_test_1`, …).
- **Host run:** inside a host project `php artisan test --compact app-modules/noerd/tests/...`.
  The host's `tests/Pest.php` is loaded instead of ours, therefore **every test file binds the test
  case itself** with `uses(Noerd\Tests\TestCase::class);` — never move that into `tests/Pest.php`.
- `src/Testing/helpers.php` holds the global test helpers (`validDetailPayload()`,
  `extractRequiredLayoutFields()`, `createNoerdUserForApp()`, `actingAsNoerdUserForApp()`,
  `assertModuleBoundary()`, …). It is deliberately NOT in the production composer autoload:
  `Noerd\Testing\TestCase` loads it through `HelperLoader`, and a host project calls
  `\Noerd\Testing\HelperLoader::load();` from its own `tests/Pest.php`. New global helpers go
  there, guarded with `function_exists`.
- **Tests prove mechanics, not configuration.** The YAML files under `app-configs/` are
  per-installation configuration: never assert their current content (titles, themes, field
  lists). Use synthetic layouts or fixture YAMLs written at runtime instead (see `docs/testing.md`).

## Code style

- Core models are named after their tables (`NoerdTenant` ↔ `noerd_tenants`, `NoerdApp` ↔
  `noerd_apps`) and never set `$table`; their relations name the keys explicitly (`tenant_id`,
  `app_id`), because Laravel derives them from the class name. A subclass that reads the
  table of its parent (mcp's `McpUser`) names it. The `Noerd` prefix stays out of everything the
  application shows: labels, buttons, translations ("New Tenant").
- Laravel Pint with the `pint.json` in this repository. Run `composer lint` (check) /
  `vendor/bin/pint --dirty` (fix) from the PACKAGE root; CI enforces `pint --test`. A host-root
  `--dirty` run skips the files of this submodule — name the paths explicitly there.
- PHP 8.5+, `declare(strict_types=1)` in every PHP file, strict comparisons, explicit return types,
  constructor property promotion, `$guarded` instead of `$fillable`.
- Comments, Artisan prompts, docs and commit messages are written in English.
- YAML is always block style, never flow style. Icons are Lucide icons (lucide.dev) by kebab-case
  name; a module's own icon is a React component registered as `{module}::icons.{name}`.

## Architecture guardrails

- **Generic first.** A feature that more than one module needs lives ONCE in the core: in the
  resource layer, in the presenters, or in a registry
  (`src/Services/*RegistryService.php`, `src/Shell/ShellRegistry.php`). Never ask modules to duplicate
  framework behaviour.
- **Everything through the gateway.** A screen, the REST API and MCP read and write records only
  through `ResourceGateway`; a controller never writes a record itself. The static API of a resource class
  (`CustomerResource::find()`, `Resources\Record`, `Resources\ResourceQuery`) is the gateway too, as
  the person of `Services\ResourceContextService`; the hooks of a resource are `newQuery()`,
  `findRecord()`, `performCreate()`, `performUpdate()`, `performDelete()`. `Noerd\Layout` and
  `Noerd\Resources` know no frontend, and HTTP only in `Resources\Api` and for files, limits and
  the page an answer goes on to.
- **One route line per screen class.** `Route::noerd(uri, Class::class)` names a resource,
  settings, `Dashboard\Dashboard` or `CustomPages\CustomPage` class; `Services\ScreenResolverService::ofClass()` reads its
  screens (a resource: list and form) and the pages its YAML names, and
  `Http\PendingScreenRegistration` registers their routes with the `Data\Screen` metadata the
  generic controllers (`ResourceController`, `SettingsController`, `DashboardController`, `CustomPageController`) read;
  `DialogController` serves the dialogs under the routes of their resource. What falls out of list,
  detail and dialog is a custom page — a `CustomPages\CustomPage` class with its custom YAML, whose `#[Tool]`
  methods the page and MCP call (`docs/custom-pages.md`). A new kind of page is a `ScreenKind`, a
  case of `ScreenResolverService::ofClass()` and its routes there — never a macro of its own.
- **No controller beside the core's.** The flow of a list and a form lives in `Http\ResourceListing` and
  `Http\ResourceForm`, which call nothing but the gateway; what a module may change is a hook of `Resources\Resource`.
- **Frames.** A modal is the page of a route loaded above the current one (`Noerd\Http\Frame`). A
  controller redirects after a write; `Frame::answer()` (in `HandleInertiaRequests`) hands a frame
  that redirect as JSON in the one form `Http\FrameAnswer` (`flash`, `redirect`, `close`), and every
  refusal is `Http\Refusal` (`message`, `conflict`, `errors`) on the screen, REST and MCP — the
  contract is `testing/spec/answers.json` of `@noerd/react`. A YAML names a target with `route:` and
  `in: modal|page|tab`.
- **Config.** `config/noerd.php` holds the package defaults AND is the file `noerd:install`
  publishes into the host; a new config key goes there, and `noerd:update` reports it to existing
  installations.
- **YAML copies.** The package's own app configs live in `app-configs/` (setup and profile). When
  the framework changes a shipped YAML, both the package copy and the install/update command that
  publishes it must be updated. A resource has no YAML: its contract is its class and its screens
  (`ResourceDirectory`, `ScreenContract`).
- **The YAML is a language of its own.** `resources/schema/app-configs.json` defines its keys; the runtime, `noerd:lint`,
  the editor and the docs read that file. A new key goes there first, and never carries a PHP class, a config key or
  a Laravel rule: other backends read the same YAML, draw the same pages and pass the cases of
  `testing/spec` in `@noerd/react`.
- **One binder for everything that runs.** `Definition\BoundMethod` reads the signature of actions, dialogs, lookups
  and `#[Tool]` methods; steps are `void` and speak through `answer()` / `then()`.

## When you add or change a framework feature

1. Implement it generically with a Pest test.
2. Document it in the matching `docs/*.md` page and link it from `docs/README.md` if it is a new page.
3. Update the agent-facing rules: `resources/boost/guidelines/core.blade.php` (hard rules, wrapped
   in `@verbatim`) and, if the workflow changed, the relevant skill in `resources/boost/skills/`.
   Keep it short: what the schema or `noerd:lint` reports is no rule of the guideline, how something is done stands
   in a skill or in `docs/`. `BoostGuidelineTest` proves that it renders, `DocumentationExamplesTest` that every YAML
   example holds against the schema.
4. If the `noerd:make-*` generators are affected (stubs in `src/Commands/stubs/`), update them and
   their tests in `tests/Commands/`.
