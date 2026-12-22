@verbatim
## Noerd Framework

Noerd (`noerd/framework`) builds multi-tenant Laravel applications on Inertia and React from YAML. One
definition of a record type serves the screens, the REST API, MCP and AI agents. This block holds the
building blocks and the hard rules. The how-to is in the documentation (`vendor/noerd/framework/docs/*.md`,
`app-modules/noerd/docs/*.md` in a checkout) and in the skills `noerd-list-development`,
`noerd-detail-development`, `noerd-modal-development`, `noerd-module-development` and `noerd-testing`:
read the page before you build the feature.

### The building blocks

| You need | Build | Generator |
|---|---|---|
| a list and a form of a record | a RESOURCE: class, list YAML, detail YAML, one route line | `noerd:make-resource {Model} --app=` |
| a step that runs at once | an ACTION in `src/Actions/` | `noerd:make-action {Name} --resource=` |
| a step that asks for input first | a DIALOG in `src/Dialogs/` with its dialog YAML | `noerd:make-dialog {Name} --resource=` or `--app=` |
| a value that is read, nothing changes | a LOOKUP in `src/Lookups/` | `noerd:make-lookup {Name} --resource=` |
| settings of the tenant | a settings YAML and its model | `noerd:make-settings {Model} --app=` |
| the start page of an app | a DASHBOARD in `src/Dashboards/`, cards in its YAML | `noerd:make-dashboard --app=` |
| a page none of these can draw | a CUSTOM PAGE in `src/CustomPages/` with `#[Tool]` methods | `noerd:make-custom-page {name} --app=` |
| an app, a module, a form theme | — | `noerd:make-app`, `noerd:make-module`, `noerd:make-theme` |

- What the generators write IS the structure. `vendor:publish --tag=noerd-stubs` copies their stubs into
  the project.
- Only a custom page has a surface of its own. Try list, form and dialog first.
- Check every change with `php artisan noerd:lint` (unknown keys, fields, routes, steps, missing
  `channels:`) and `php artisan noerd:channels` (what screen, REST, MCP and agents offer, `-v` names the
  calls). `noerd:schema` writes the JSON Schema of the YAML for the editor.

### Routes

- ONE route line per class: `Route::noerd('{uri}', {Class}::class)` behind `['noerd']`, for a resource, a
  settings model or class, a dashboard, a custom page or a dialog without a resource. The class decides the
  routes, its YAML the page. `->name()`, `->only()`, `->except()` and `->middleware()` reach the whole line.
- A resource gets `{base}.index|create|store|show|edit|update|destroy` plus `bulk`, `reorder`,
  `action`, `dialog`, `type-dialog`, `lookup`, `type-lookup` and `changed`. `show` is the record to read, `edit`
  its form, both from the same detail YAML. The parameter is `{modelId}`.
- Never a controller, a `Route::get()` or a hand-written route list for a screen one of these classes serves.
- A route that writes for another reason names it: `->outsideChannels(OutsideChannels::Account)`
  (`Administration`, `Shell`, `AppApi`, `Webhook`).
- A page below the noerd area builds its URI with `RoutePrefix::path('setup')` / `path('profile/…')`, never
  with a literal. Links go through route names.

### Files are found by their name

- A resource finds its YAML by its model (`Absence` → `lists/absences-list.yml`,
  `details/absence-detail.yml`), a dialog by its class (`ReviewAbsence` → `dialogs/review-absence-dialog.yml`),
  settings by the model or class, a dashboard and a custom page by the class (`custom/customer-file.yml`).
  `$listYaml`, `$detailYaml` and `$yaml` are set only for another name (`false`: none).
- Resources, actions, dialogs, lookups, dashboards and custom pages are discovered in their folders,
  subfolders included. Nothing registers them.
- The pages of lists, forms, settings and dashboards are generated and may be changed or DELETED: without
  them the generic page of their kind in `@noerd/react` draws the YAML. Only a custom page needs its file.
- `src/Services/`: it does something or keeps state, every class is named `{Name}Service`.
  `src/Helpers/`: static classes only. `src/Data/`: objects that carry values. There is no `Support` folder.

### Who and where: every screen YAML says it

- `apps:` (a list of tenant apps, one usable app suffices) and/or `access: members|admin` are MANDATORY in
  a list, detail, settings, dashboard and custom YAML and in the YAML of a dialog without a resource. One
  guard reads them on every channel. A YAML narrows, never widens. A page of the person's own data is a custom
  page with `access: profile` (no `apps:`): every signed-in person, the profile area, open while impersonating too;
  it reads and writes only `$this->user()`'s data — never a hand-written controller for it.
- `channels:` is MANDATORY too: `screen`, `api`, `mcp`, `agent`. A file exists only on the channels it names;
  `api` serves the RECORDS of a resource only (list, read, create, update, delete) — never an action, dialog,
  lookup or tool of a custom page, so a dialog or custom YAML never names it;
  `NOERD_REST_ENABLED=false` (`noerd.resources.api.enabled`, read only through `Helpers\RestFeature`) closes the whole REST API with a 404;
  no channel follows from another. An entry that names a step may narrow it with `channels:` of its own.
- `agent` is opened on purpose, file by file. An agent of laravel/ai acts as its agent user and gets the
  intersection of the `agent` channel, its registration and that user's permissions. It asks nobody, so never
  open it for a step that sends or books unless you were asked to.
- A YAML names resource KEYS, routes, actions and picklists, never a PHP class, a method or a file of the frontend.
- Two copies: the project's `app-configs/{app}/…` and the module's `app-configs/{app}/…`. The project's copy
  wins WHOLE, so keep both in sync. `noerd:lint` warns where `apps:`, `access:` or `channels:` differ.
- Only the folder of the app that OWNS the screen counts, on every channel.

### Resources

```php
final class CustomerResource extends ModelResource
{
    public static function model(): string
    {
        return Customer::class;
    }
}
```

- EVERY read and write of a record goes through the `ResourceGateway`: tenant, permission, validation,
  transaction and version check, alike on every channel. Never `Model::create()`, `->save()` or `DB::` in a
  page or a channel, never a second query or search beside the resource.
- Code acting for a person uses the static API: `CustomerResource::findOrFail($id)->update([...])`,
  `create()`, `where()->get()`, `search()`, `act()`. Code without a person (a job, an import, a checkout)
  calls the DOMAIN SERVICE, which holds the logic and checks no permission.
- The FIELDS come from the table and the screens; there is no resource YAML. `contract()` only adds what
  neither can say: `internal` (no channel may see it), `readOnly`, `createOnly`, `writeOnly`, `filterable`,
  `sort`, `plural`, `label`, `operations`, `tenantColumn`, `filters`, `hints`. A NEW column is a field at once;
  a column named like a secret is write-only until you say otherwise.
- A channel reads and writes only what the YAML shows: a list answers its `columns`, a form its `fields`. A
  value a client needs but the page does not draw is named with `show: false`. The rules of the form
  (`required`, `readOnly`, `min`, `max`, …) hold on every channel; `readOnly` holds also while a condition hides the field,
  and a form with `readOnly: true` refuses to change or delete the record. A JSON column shown in part (`settings.color`) keeps every key the form does not name.
- `api`, `mcp` and `agent` REFUSE an unknown filter, field or argument and a changed read-only value; a screen ignores it. A violated unique index or
  foreign key of the record's own table is refused by the gateway, so never add a check of your own for it.
- The LIST YAML decides search (`searchableColumns`), filters, sorting and views on every channel. The state of a
  list is its URL; the sorting, filters, view and rows per page a person chose come back for the session
  (`Helpers\ListState`), never the search. The core keeps no named filters.
- Hooks of the class: `performCreate()`, `performUpdate()`, `performDelete()`, `newQuery()`, `findRecord()`,
  `applyFilters()`, `searchWord()` (one word of the search), `applySearch()`, `order()`, `currentValue()` (a computed value), `eagerLoads()`,
  `relationForms()`, `relatedColumns()`, `defaults($given)` (start values of a new record),
  `reactions()` (what follows while a field is edited), `detailLayout()` (rules that depend on data: locked, dropped or
  required fields, a locked form, the allowed options — on EVERY channel), `listLayout()` / `screenLayout()` (what only
  the screen draws: notices, buttons, labels) and `listProps()` / `detailProps()` (further props of the page).
- A choice accepts only an offered or the stored value on every channel; `allowOther: true` accepts any.
- A write that has something to tell the person once (a password) calls `$this->answer(message, record, lines:)`.
- Why a record must stay is `deletionBlocker()` of its MODEL, so no path deletes it.
- A column of a related record is named by the Eloquent relation: `defaultAddress.locality`. It is read only
  while the person may read that type, and written only through `relationForms()`.
- The title of a record is the first text column of its list, or the column with `recordTitle: true`.
- Another module adds fields, actions or a deletion reason with a `ResourceExtension`
  (`resourceExtensions()` of its provider). The owning module never knows it.

### Actions, dialogs, lookups and tools

```php
final class RunOffboarding extends Action
{
    protected string $resource = OffboardingResource::class;

    protected bool|string $confirm = 'Run the offboarding now?';

    public function description(): string
    {
        return 'Runs the planned offboarding now.';
    }

    public function handle(EmployeeOffboarding $offboarding, EmployeeOffboardingService $employeeOffboardingService): void
    {
        $employeeOffboardingService->run($offboarding);
        $this->answer(__('The offboarding was run.'));
    }
}
```

- `handle()` is bound by type: a model gets the record (never nullable; without the parameter the step
  runs on no record), a class the service from the container, everything else is INPUT. Its PHP type is
  its schema, `#[Input]` adds meaning and rules.
- Actions and dialogs are strictly `void`. They tell something ONLY through `$this->answer(message, record:,
  data:, counts:, lines:, url:, file:)`; a dialog goes on to the next one with `$this->then(Next::class, $record)`.
- An ACTION takes no input. A DIALOG takes the fields of its dialog YAML, the same on every channel. A LOOKUP
  returns a value and changes nothing. A machine client that sends an undeclared field is refused.
- CREATE, UPDATE, DELETE ARE NO ACTIONS. If a client could reach the result through `update_{key}`, the step is
  a second way to the same thing: make it that write. What should be planned, kept or listed gets a resource.
- `$resource` is mandatory for an action and a lookup. Only a dialog may stand alone: a procedure over several
  records, with its own route line and `apps:` / `access:` in its YAML.
- `$permission` (default update), `$requires` (a named action), `$bulk`, `$destructive`, `$confirm` (the
  question, or true), `$channels` (what the step technically needs), `unavailable()` (why it cannot run now — a
  form button shows it disabled with the reason, so never repeat the rule as a `showIf`) and
  `defaults()` of a dialog are the whole configuration.
- The YAML names a step where a person finds it: `action:`, `dialog:` or `lookup:` on a button, in the row
  menu, in `bulkActions:`, in the header of a list or in the quick menu. A step NO screen names runs on NO
  channel. A lookup only clients need stands under `lookups:`.
- Names are the class in snake_case and unique across the installation; they are the MCP tool names.
- A file is an input field (`type: file`) or an answer (`Download::of()`, `::write()`, `::file()`), on every
  channel. Never a download controller.
- A step that takes minutes dispatches a job of its module and answers that it started; the job stores its outcome
  on the record.

### Custom pages

- `final class CustomerFile extends CustomPage`: `props(?Model $record, array $query)` is what the page starts
  with, `$resource` names the resource of a page of one record, `$resources` further ones it works with.
- ONLY methods marked `#[Tool('description', readOnly:, confirm:, destructive:, requires:, channels:)]` can be
  called, on every channel the custom YAML opens (MCP `{key}_{tool}`). Parameters bind like `handle()`.
- A read-only tool needs the access of the page, a writing one runs in a transaction and needs the write
  permission of the record — on a page without a record a `requires:` or `access: admin|profile`, else it is
  refused. It writes through the static API of a resource, the gateway with
  `$this->context()` or a domain service.
- The page calls them with `useCustomPage()` (`page.addNote.run({ note })`), embeds lists and forms with
  `<EmbeddedPage :url>` and opens pages with `useSurface().follow({ url, modal: true })`. Opening a page never
  writes. An agent must get through the whole procedure with the tools alone.

### YAML vocabulary

- A field or column is `field:`, the width of a field in the 12-column grid `span:`, of a column `width:`.
- A target is `route:` + `in: modal|page|tab` + `arguments:`, a foreign address `url:`, the "+" of a navigation
  entry `newRoute:`. `$modelId`, `$column` of the row or the record, `$userId` and `$today` fill in arguments.
- A choice is `options:`: a list of `value`, `label`, `color`, or `picklist: {name}`, or `collection:`.
- A file of the media library is `type: mediaFile` (`accept: image|pdf`), several records of another resource
  `type: pickMany` (`resource:`, `filters:`) — never a field type of a module for either.
- Rules are neutral: `required`, `min`, `max`, `pattern`, `format`. Conditions: `showIf`, `showIfNot`.
- A figure is `count:` with `resource` + `filters` or `lookup` + `arguments`: on relation tiles, tabs,
  navigation entries and dashboard cards. `type: lookup` shows the answer of a lookup inside a form.
- Lists: `openRecord`, `bulkActions`, `enableBulkDelete`, `summary`, `displayMode: grid`, views as
  `{list}--{view}.yml`, `groupBy` (headings with subtotals), `editable: true` on a column, `reorder: {field}`.
- Forms: `tabs`, `actions`, `relations`, `quickCreate`, `saveLabel` (also variants with `showIf`), `saveConfirm`, `readOnly`, `deleteLabel`,
  `positions`. Defaults are YAML (`default: +14 days`).
- Block style only. Few comments; a commented-out option must work once its `#` is removed.
- Nothing language-specific in a YAML: the same files serve a backend in another language.
- A new value is a read-only field of the resource or a lookup, never a `*_display` column or a formatter in a page.
- Icons are Lucide names (`icon: settings`), tenant apps `lucide:{name}`.

### Frontend

- The frontend is `@noerd/react` on Inertia. A module ships its pages, field elements and shell entries in
  `resources/js/`, registered by `resources/js/noerd-module.ts`.
- The server sends data only: page names, element names, theme names, never HTML, a file of the frontend or a CSS class.
- A modal is a FRAME: the page of a route loaded above the current one. A controller of your own redirects after
  a write, the middleware turns that into JSON for a frame. Never a `Frame::active()` branch for it.
- Controls come from `@noerd/react/components/ui` (menus, popovers, tab bars, inputs, buttons). Ask with `ask()`,
  never `window.confirm`. Write with the runtime of `@noerd/react`, never with `fetch` of your own.
- `<NoerdList>` takes the props `cells` (by field), `empty`, `toolbar` and `actions`. Change what is special, keep
  the rest; never rebuild a list, a filter or a form by hand.
- noerd's files are `resources/js/noerd/` and `resources/css/noerd.css`; the host's own frontend stays untouched.
- One form theme per installation (`noerd.appearance.theme`), never a `theme:` in a YAML, never a change of a shipped one.

### Tenants

- EVERY model with records of a tenant uses `Noerd\Traits\NoerdModel` and has a filled `tenant_id`, also in a
  project with one tenant. Never `$fillable`: `protected $guarded = []` or only the sensitive attributes, which
  are then read-only on every channel.
- The tenant is decided ONCE at the entry and never handed on. Code behind it reads
  `TenantHelper::requireTenantId()`. Without a tenant a query THROWS.
- Code without a person opens it: `TenantContextService::run($model->tenant_id, fn () => …)`. A cron selects
  `->acrossTenants()` and runs each row in its tenant; one query for a known tenant is `->ofTenant($id)`;
  platform data without a tenant is `TenantContextService::system()`. `withoutGlobalScopes()` is none of these (`noerd:lint` reports it).
- Never write code that behaves differently for one tenant. Whether a screen speaks of tenants is
  `Noerd\Helpers\Tenancy::multiple()` (`noerd.tenants.enabled`, `NOERD_TENANTS`, off by default, or several tenants in
  the database); a navigation entry asks `showIfFeature: multipleTenants`, a route `->middleware('noerd.feature:multipleTenants')`.
- Memberships only through `NoerdTenant::addMember()` / `removeMember()`, apps through `assignApp()` /
  `removeApp()`, a tenant through `TenantProvisioningService`. In the core these are console commands.
- Settings are a `TenantSingleton`: `Model::forTenant()`, never `firstWhere('tenant_id', …)`.

### Permissions

- Every check goes through `Noerd\Helpers\AccessHelper` and fails closed. The gateway asks it for you; a page of
  your own asks itself. Never `isAdmin()` for object access. A `noerd.*` gate answering `null` leaves the case to
  the profile baseline.
- The profiles `Admin` and `User` may both do everything in the core. Finer rules are grants of a permissions
  module; prove a refusal in a test with `allowOnlyReading()`.
- An operation beyond CRUD that is granted on its own is a NAMED ACTION:
  `ActionPermissionRegistryService::register('{module}_{action}', 'Label')`, asked with `$requires`.
- Look up an account by `NoerdUser::findForLogin()`, sign in through `NoerdAuth::guard()->login()`. A further way
  to sign in is a module, never a change of the core login.

### Modules

- A module never uses a class, page or YAML of another optional module. It reads foreign records through that
  module's service, its resource or `TenantRecords`. `assertModuleBoundary()` proves it; required modules stand in
  `composer.json` and `getRequiredModules()`.
- Every module ships `noerd:install-{module}` and `noerd:update-{module}`. Publishing is DECLARED
  (`getConfigFiles()`, …), steps of its own go into `ensureModuleSetup()`: idempotent, asking nothing.
- What a module adds to another module's screen it writes into the PROJECT copy: `ensureDetailFields()`,
  `ensureDetailActions()`, `ensureDetailTabs()`, `ensureDetailRelations()`, `ensureListColumns()`,
  `ensureAppNavigation()`.
- The provider extends `NoerdModuleServiceProvider`; registrations go into `relationFields()`, `fieldTypes()`,
  `picklists()` and `resourceExtensions()`. The shell (quick menu, top bar, login, header tools) is
  extended through `ShellRegistry` only, independent of the selected app. An export of lists is such a header tool
  (`download: true`) on `ListRecordsService`; the core has none.
- A migration creates ONE table and leaves an existing one alone (`Schema::hasTable()`). After the first release
  a further migration may ADD a column or an index where it is missing (nullable or with a default); no renames, no data
  changes. Seeders are demo data; data an installation needs comes by a migration and the `TenantAppAssigned`
  listener.
- Fields of ONE project live in `custom_attributes` (`field: custom_attributes.my_key`), never in a module.
- Features more than one module needs belong into the core, once.
- Config values are fixed project decisions; an environment variable only where servers may differ. Never read
  `env()` outside a config file.

### Language and formats

- The English text IS the key (`__('Invoice')`, `label: Invoice`, `{__('Dashboard')}` in a page); the
  module's `resources/lang/{de,es,fr}.json` translate it, and a new text goes into all three. Code, comments and
  docs are English.
- Amounts, numbers and dates are formatted by `CurrencyHelper` and `FormatHelper` (documents:
  `formatForDocument()`, `documentDate()`), never by hand, never with a literal currency or locale.

### Tests

- Pest, in the module. A test proves MECHANICS with synthetic layouts (`writeScreenYaml()`), factories and
  fixtures, never the current content of a shipped YAML.
- Tests never read the project's `app-configs/`: they read a fresh copy of what the modules ship
  (`appConfigsPath()`); what an install adds to a foreign YAML a test writes itself. Code builds every path into the
  app configs with `AppConfigsPath::absolute()`, never with `base_path('app-configs/…')`.
- Pages are tested over HTTP: `assertInertia()`, a frame with `X-Noerd-Frame: modal`, `Accept: application/json` and
  `X-Requested-With: XMLHttpRequest`. Prove the tenant (404), the permission (403) and the validation (422).
- `actingAsNoerdUserForApp('{APP}')` is the user fixture, `validDetailPayload()` a complete payload. Suites without
  `Noerd\Testing\TestCase` load the helpers with `\Noerd\Testing\HelperLoader::load();`.
@endverbatim
