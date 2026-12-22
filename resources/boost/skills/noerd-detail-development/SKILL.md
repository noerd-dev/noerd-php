---
name: noerd-detail-development
description: "Use this skill when creating or changing a Noerd form (the detail page of a resource: details/*-detail.yml, its resource class, its route line Route::noerd() and its page {Entity}Detail.tsx) or a settings form: record forms, form fields and tabs, relation fields, relation forms, custom field elements, form buttons, a list inside the form, form themes (default/compact/numbered) or what happens before and after a save. Triggers on 'add a form/detail for X', 'add a field/tab', 'add a button to the form', 'link the record to Y', 'show related records in the form', 'add a settings page'. Applies to every module built on noerd/framework."
license: MIT
metadata:
  author: noerd
---

# Noerd Detail Development

A noerd form is the detail page of a RESOURCE. The resource (a PHP class) holds the
fields, the rules and the writes; one route line names the resource class
(`Route::noerd('{app}/things', ThingResource::class)`) and the core's generic controller reads the
record through the `ResourceGateway`, presents the detail YAML (`Noerd\Presenters\DetailPresenter`)
and takes the save — no controller of the module. A generated page renders it with `<NoerdDetail>` of
`@noerd/react` (delete the page and the generic form draws the YAML). The same YAML
is the form (`create`, `edit`) and the record to read (`show`). Hard rules:
`noerd/framework` Boost guideline. Docs: `vendor/noerd/framework/docs/resources.md`, `detail-view.md`,
`field-types.md`, `custom-fields.md`, `relation-forms.md`, `themes.md`, `settings-page.md`.

## 1. Decide the shape

| Situation | What to do |
|---|---|
| A form of a model | `noerd:make-resource {Model} --app={app}` — list and form come together (see `noerd-list-development`, step 2) |
| More or other fields, tabs, buttons | The detail YAML (step 3) |
| A rule that must hold on every channel (API, MCP) | The resource class or its domain service |
| A start value, a field filled in while another is edited | `defaults()` / `reactions()` of the resource (step 4) |
| The record to read, without inputs | Nothing: `show` renders the same detail YAML (step 2) |
| A field that looks different | A field type with an element of the module (step 5) |
| A tenant setting, no record | A settings form (step 7) |
| Something that is no form at all | A custom page (`noerd:make-custom-page`, see `noerd-module-development`) |

## 2. What the generator wrote

- `details/{entity}-detail.yml` (both YAML copies) — the fields of the table
- the route line `Route::noerd('{app}/{entities}', {Entity}Resource::class)` (the list and the form;
  `->except(['create', 'store'])` for a form whose records are not created on the screen): `create`,
  `show` and `edit` render the page `{app}/{Entity}Detail` (named after the detail YAML)
- `resources/js/pages/{Entity}Detail.tsx` (project: `resources/js/noerd/pages/{app}/`):

```tsx
import NoerdDetail from '@noerd/react/components/detail/NoerdDetail'
import type { DetailData } from '@noerd/react/components/detail/types'

export default function ThingDetail({ detail }: { detail: DetailData }) {
    return (
        <NoerdDetail
            detail={detail}
            // header={({ form }) => …}        replaces the YAML title
            // actions={({ form }) => …}       extra buttons after the YAML actions
            // panels={{ 2: ({ form }) => … }} markup below the fields of tab 2
            // footer={({ form }) => …}        replaces Delete/Save
        >
            {/* below the tabs */}
        </NoerdDetail>
    )
}
```

The routes come from that line: `{app}.{entities}.create`
(new record), `.edit` (the form, `{app}/{entities}/{modelId}/edit`), `.show` (the record to read,
`{app}/{entities}/{modelId}`), `.store`, `.update`, `.destroy`, `.changed`, `.action`, `.dialog`. The same URL works as a
full page and as a modal above the list (see `noerd-modal-development`).

**The record to read** — `show` renders the SAME detail YAML without inputs: title, tabs, actions, conditions and labels stay, the
page renders in the hidden `display` theme (each value as text,
`field.resolved.display` = `{format, text, phone}`), and nothing can be written
(`detail.page.readOnly` true, `canSave` / `canDelete` false, `detail.form.fields` empty,
`detail.urls.save` null). Never a second YAML or a page of its own for reading a record. A list
opens it with `openRecord.as: show` (see `noerd-list-development`).

## 3. The detail YAML — `details/{entity}-detail.yml` in BOTH places

The module template `app-modules/{module}/app-configs/{app}/details/` AND the installed copy
`app-configs/{app}/details/`. A detail YAML is a pure form: `title`, `description`,
`tabs`, `fields`, `actions`, `relations`. Field names are the record's field names — no prefix.

```yaml
title: Thing
tabs:
  - number: 1
    label: Master Data
  - number: 2
    label: Notes
  - label: Positions                 # another page inside the form (an embedded list)
    route: '{app}.thing-positions.index'
    arguments:
      thing_id: $modelId
    requiresId: true
actions:
  - label: Addresses
    route: customer.addresses.index
    arguments:
      customer_id: $record.customer_id
  - label: Close                     # an action class of the resource
    action: close_thing
relations:                           # tiles with a count above the form of a saved record
  - label: Positions
    icon: list
    route: '{app}.thing-positions.index'
    arguments:
      thing_id: $modelId
    relation: positions              # counts the Eloquent relation of the model
fields:
  - field: name
    label: Name
    type: text
    span: 6
    required: true
  - field: status
    label: Status
    type: select
    span: 6
    options:
      - value: open
        label: Open
      - value: done
        label: Done
  - field: customer_id
    label: Customer
    type: customerRelation
    span: 6
  - field: due_at
    label: Due
    type: date
    default: '+14 days'
    span: 6
  - field: closed_reason
    label: Reason
    type: textarea
    span: 12
    showIf:
      field: status
      value: done
  - field: custom_attributes.color
    label: Color
    type: text
    span: 6
  - field: notes
    label: Notes
    type: textarea
    span: 12
    tab: 2
```

- **Channels:** `channels:` is mandatory and says where the form exists: `screen`, `api`, `mcp`, `agent`; a
  file that names none exists nowhere. Without `screen` there is no page to create, show or edit a record, without
  `api` / `mcp` no get, create, update and delete there. In a dialog YAML it narrows the action.
- **Fields:** `field` (a field of the resource, `custom_attributes.{key}` or a relation form path
  such as `billingAddress.locality`), `label`, `type`, `span` (12-column grid), `required`,
  `readOnly`, `show: false` (read and written, not drawn), `min`, `max`, `pattern`, `format`, `default` (relative dates `today`, `+14 days`), `placeholder`, `helpText`,
  `options`, `tab`, `showIf` / `showIfNot` (a field name, or `field` + `value`), `type:
  block` (nested `fields`, `title`, `cols`), `type: spacer`. A field the resource does not declare
  is not rendered and never written. The controls are the core's: a `select` /
  `setupCollectionSelect` becomes a searchable field above ten options by itself (touch devices keep
  the native picker), `belongsToMany` is a searchable chip list, `helpText` a tooltip behind a
  question mark — nothing to configure in the YAML.
- **Rules:** the resource's fields are the hard rules on every channel; the YAML adds `required`,
  `readOnly`, `default`, the rules of the field type and `min`, `max`, `pattern`, `format` — on every
  channel too. A hidden field is not validated. Validation runs only in the gateway; the error lands on the
  field and its tab is marked.
- **Tabs:** `number` + `label` is a panel of the form (`tab: n` on its fields); `route:` +
  `arguments:` embeds another page (a list narrowed to this record, `requiresId: true`),
  `in: page` leads away; `count:` shows a figure on the tab. `showIf` works on tabs too. The tab bar (arrow keys, focus, the panels kept
  mounted) is `<NoerdDetail>`'s — never build tabs of a form in the page.
- **Actions:** buttons above the form: `route:` (above the form, `in: page|tab` elsewhere) or `url:`, with `arguments:` (`$modelId`, `$record.{field}`), `icon`, `confirm` (a link's
  question; a button naming `action:` asks the action's `$confirm`), `showIf`. They need a saved record unless `requiresId: false`. A button that RUNS something names
  `action:`, `dialog:` or `lookup:` (a lookup that answers a file downloads it).
- **Figures inside the form:** `type: lookup` with `lookup:`, `arguments:` and `valueType:` shows what a
  lookup answers for the saved record.
- **The form itself:** `quickCreate`, `saveLabel` (a text, or variants `- {label, showIf}` — the first that
  holds wins, one without a condition is the fallback), `saveConfirm` (asked before a save), `readOnly: true` (a
  record only to read), `deleteLabel`, `deleteMessage`.

## 4. Behaviour beyond the YAML

The resource class decides it, on every channel:

```php
final class ThingResource extends ModelResource
{
    public function __construct(private readonly ThingService $thingService) {}

    public static function model(): string
    {
        return Thing::class;
    }

    // What a new record starts with; $given is what the address or the client named.
    public function defaults(array $given = []): array
    {
        return ['country_code' => ThingSettings::forTenant()->default_country_code];
    }

    // What follows while a field is edited.
    public function reactions(): array
    {
        return ['customer_id' => fn(array $values): array => $this->thingService->customerPicked($values)];
    }

    public function performCreate(array $data): Model
    {
        $thing = $this->thingService->create($data);
        $this->answer(__('The thing was made and announced.'), $thing);

        return $thing;
    }
}
```

- `detailLayout($layout, $query, $modelId)` holds the rules that depend on data (a locked, dropped or required
  field, a locked form, the allowed options) on every channel; outside the screen `$query` holds only the scopes.
  `screenLayout($layout, $query, $modelId)` runs after it, on the screen alone: a notice, buttons, labels. Never lock
  a field there. `detailProps($record, $query, $readOnly)` hands the page further props.
- The domain service holds the rules and checks no permission. Every write runs in one transaction of the
  gateway: tenant, permission, version (a changed record answers 409) and rules.
- A step on the record is an action, a dialog or a lookup class a button names — see
  `noerd-modal-development`. Why a record must stay is `deletionBlocker()` of its model, which refuses every
  delete and hides the button.
- The parent of a new record comes from `scopes:` of the detail YAML and the query string
  (`?customer_id=…`), never from a hidden form field.
- A file field (`type: file`) hands `handle()`, `performCreate()` and `performUpdate()` an `UploadedFile`, on
  every channel.
- After a save in a modal, the pages beneath read their data again by themselves — no event code.

## 5. Relation fields, relation forms, field elements

- **Relation field** (`type: customerRelation`): registered by the owning module's provider:

  ```php
  protected function relationFields(): array
  {
      return [
          'thingRelation' => RelationFieldDefinition::model(
              listRoute: '{app}.things.index',   // the list it picks from (opened with ?select=1)
              detailRoute: '{app}.things.edit',  // the form it opens
              modelClass: Thing::class,
          ),
      ];
  }
  ```

  `scope: ['customer_id' => 'id']` narrows the picker by a field of the form, `recordFields:` hands
  fields of the related record to the element, `element: '{module}::{name}'` draws it with an
  element of the module. The generator maps a foreign key column to its registered type.
- **Relation form** (`billingAddress.locality` in the same form): declared by the resource,
  `relationForms()` returning `RelationFormDefinition::make('billingAddress')->persistUsing(...)`;
  the gateway validates and saves it in the same transaction. See `docs/relation-forms.md`.
- **Own field element:** a file `resources/js/fields/{name}.tsx` (registered by the module's
  `noerd-module.ts` as `{module}::{name}`) and a field type in the provider:

  ```php
  protected function fieldTypes(): array
  {
      return ['colorSwatch' => FieldTypeDefinition::element('{module}::color-swatch')];
  }
  ```

  The element gets `{ field, extra }` and binds its value with `useField(props)` of
  `@noerd/react/hooks` (`model`, `setModel()`, `label`, `errors`, `readonly`). The optional
  resolver of `FieldTypeDefinition::element()` answers `extra` (plain data, never HTML).
- **Controls of an element** come from `@noerd/react/components/ui` (`docs/ui-parts.md`):
  `InputControl` / `TextArea` (text), `ChoiceControl` (a choice, searchable above ten options by
  itself), `ChoiceMultiple` (several, calls `onAdd` / `onRemove`), `CheckboxControl`, `Toggle`, `Button`;
  `InputLabel` shows the field's `helpText`. Never import `@ui-sdk/*`, never build a dropdown,
  popover, tooltip or click-outside handler in an element:

  ```tsx
  import ChoiceControl from '@noerd/react/components/ui/ChoiceControl'
  import InputError from '@noerd/react/components/ui/InputError'
  import InputLabel from '@noerd/react/components/ui/InputLabel'
  import { useField } from '@noerd/react/hooks'
  import type { FieldConfig } from '@noerd/react/components/detail/types'

  export default function ColorSwatch(props: { field: FieldConfig; extra?: Record<string, any> }) {
      const { model, setModel, name, label, required, readonly, errors } = useField(props)

      return (
          <div>
              <InputLabel htmlFor={name} value={label} required={required} />
              <ChoiceControl id={name} value={model} onChange={setModel} options={props.extra?.options ?? []} disabled={readonly} invalid={errors.length > 0} />
              <InputError messages={errors} className="mt-2" />
          </div>
      )
  }
  ```

## 6. Themes

Every form has the theme of the installation, `noerd.appearance.theme` of `config/noerd.php` (`NOERD_THEME`):
`default` (label on top), `compact` (label left), `numbered` (numbered rows). Never a `theme:` in a
YAML — it is not read and `noerd:lint` reports it. `show` draws values as text by itself; a read-only
value inside a form is a field with `readOnly: true`. An own theme is a
`theme.yml` and a `look.tsx` (the row and the classes of the controls): `php artisan noerd:make-theme {name}`
(`--module={module}`), see `docs/themes.md`. An element that needs more is a file beside them, named like the
element. It builds its controls from `@noerd/react/components/ui/…` — these parts carry the keys and the
popups — and never imports `@ui-sdk/*`.

## 7. Settings forms

A tenant setting is no resource. `php artisan noerd:make-settings ThingSettings --app={app}` writes the YAML
`settings/{name}.yml`, the page and ONE route line naming the model, a `TenantSingleton`:
`Route::noerd('{app}/settings', ThingSettings::class)`. Nothing registers it. Only settings with rules or steps
the YAML cannot state get a class (`--with-class`, `extends Noerd\Settings\Settings`: `model()`, `rules()`,
optionally `save()` and `layout()`); the route line then names the class. `channels:` of the YAML with `mcp`
lets a chat read and change them. Reference: `docs/settings-page.md`.

## 8. Navigation, translations, tests

- The form is reached from its list (row click, "New" action) or a navigation entry's
  `newRoute: {app}.{entities}.create`.
- Labels are English; the translations go into the module's `resources/lang/{de,es,fr}.json`.
- Test over HTTP (see `noerd-testing`): `GET /{app}/things/{id}/edit` → `assertInertia()` on
  `detail.record.*`, `GET /{app}/things/{id}` → `detail.page.readOnly`, `POST` / `PUT` with
  `['record' => [...]]` → a redirect or (with `X-Noerd-Frame: modal`) JSON `{flash, redirect, close}`, a
  missing required field → `assertSessionHasErrors()` / `assertJsonValidationErrors()`.

## Done when

- [ ] detail YAML in both locations, block style, field names without prefix, only declared fields
- [ ] rules that must hold everywhere live in the resource or its domain service
- [ ] custom behaviour in the resource class or a step — no logic in the page
- [ ] relation/field types registered in the provider, elements in `noerd-module.ts`, `npm run build` run
- [ ] elements and themes build their controls from `@noerd/react/components/ui` — no `@ui-sdk/*` import, no own dropdown or popover
- [ ] `{de,es,fr}.json` updated, Pest HTTP tests green, `vendor/bin/pint --dirty --format agent` run
