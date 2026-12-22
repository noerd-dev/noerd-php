---
name: noerd-modal-development
description: "Use this skill whenever a Noerd screen needs a dialog, popup, picker, confirmation, import/review/editor overlay or a record opened on top of the current page. In noerd/framework a modal is a FRAME: the page of a route loaded above the current one. Covers opening by route (YAML route: with in: modal, newRoute:, a link from PHP, useSurface().follow() in a page), building a screen no dialog form can draw as a custom page, answering writes from a frame (JSON instead of a redirect), closing and refreshing the pages beneath, and picking a record. Triggers on 'open X in a modal', 'add a confirmation/dialog', 'let the user pick a Y', 'show the record as a popup', and on any attempt to hand-roll an overlay in a page."
license: MIT
metadata:
  author: noerd
---

# Noerd Modal Development

In noerd/framework there is no modal component. A modal is the page of a ROUTE shown above the current
page — a frame. The browser asks for the same URL it would visit as a full page and names the frame
in the header `X-Noerd-Frame: modal` (`Noerd\Http\Frame`); the server answers the same Inertia page
without the shell. The address bar keeps the page beneath and names the open modals in its hash
(`#modal=…`), so a reload or a copied link shows the page beneath with the same modals above it; the
modal's own URL opened in a fresh tab shows the same page as a full page. Every modal is therefore addressable, and every page can be a modal.
Never hand-roll an overlay (`fixed inset-0`, a conditionally drawn dialog) in a page. A dropdown menu, a
panel beside a button or a searchable list is no modal but a popup: `ActionMenu` /
`ActionMenuItem`, `Popover`, `ChoiceMenu` of `@noerd/react/components/ui/` (step 6). Docs:
`vendor/noerd/framework/docs/modal.md`, `ui-parts.md`, `actions.md`.

## 1. What do you need?

| Situation | What to do |
|---|---|
| Open a record above a list or form | Nothing: a list row opens its form above the list (`openRecord.as: show`: the record to read); elsewhere `route: {app}.{entities}.edit` (or `.show`) + `arguments: modelId: …` |
| A "New …" button | `route: {app}.{entities}.create` → the form of a new record |
| Records of a parent, above its form | `route: {app}.{entities}.index` + `arguments: {parent}_id: $modelId` (the list YAML has `scopes:`) |
| A step that asks for input first | A DIALOG (`src/Dialogs/`, `extends Dialog`): its YAML is named after the class — `ReviewAbsence` → `dialogs/review-absence-dialog.yml`, `$yaml` only for a shared one (its fields are the input on every channel), named by `dialog:` — the core serves the dialog |
| A guided procedure that belongs to no single record type (writes several records, maybe of several modules) | A DIALOG WITHOUT `$resource`: its own line `Route::noerd('{uri}', OnboardEmployee::class)`, opened by `route:`; its dialog YAML names `apps:` / `access:` (its only rule) — see `docs/actions.md` ("A Dialog Without a Resource") |
| A step that only asks "Are you sure?" | An ACTION with `$confirm = 'The question?'` — no modal, no dialog YAML |
| Run a step on one record without a dialog | An ACTION (`src/Actions/`), named by `action:` — no modal |
| Several dialogs in a row | `handle()` calls `$this->then(NextDialog::class, $record)` — the frame goes on to it, what `$this->answer()` said above its form |
| A screen above the page that no dialog form can draw | A custom page (step 3), opened by `route:` |
| "Are you sure?" in a page | `if (await ask(__('Discard the changes?')))` of `@noerd/react/runtime` — never `window.confirm` |
| Let the person pick a record | A relation field (`RelationFieldDefinition`), or `follow(..., { onSelect })` in a page (step 5) |

## 2. Open a page as a modal

**YAML** — every place that opens a page names a ROUTE with `route:`; `in: modal` opens it above the
current page, `in: page` navigates, `in: tab` takes a new browser tab, `arguments:` fills the route parameters (the rest goes into the query
string, `$name` reads a value of the place):

```yaml
# list header (`$name` reads the scope of the list)
actions:
  - label: New Address
    route: customer.addresses.create
    in: modal
    arguments:
      customer_id: $customer_id

# row menu of a list (`$id` is the row)
columns:
  - field: action
    actions:
      - label: Addresses
        route: customer.addresses.index
        in: modal
        arguments:
          customer_id: $id

```

```yaml
# navigation: the "+" of an entry
- title: Customers
  route: customers.index
  icon: users
  newRoute: customers.create
```

The buttons of a form read `$modelId` and `$record.{field}`. Left out, `in:` is `modal` for a button, a row
and the "+", and `page` for a navigation entry.

A tab of a form with `route:` embeds the page inside the form instead (`X-Noerd-Frame: embed`). A YAML never
names a file of the frontend.

**PHP** — the server hands the client a link, never a route name:

```php
use Noerd\Presenters\LinkResolver;

['url' => LinkResolver::url('customers.edit', ['modelId' => $id]), 'modal' => true]   // a link prop of a custom page
DashboardCard::make('New customer')->modal('customers.create');                  // a dashboard card
```

`LinkResolver::url()` answers the relative URL of a named route (null when it is not registered);
a record route without its `modelId` answers its `.create` sibling.

**The browser** — a page or field element opens a link it got from the server:

```ts
import { useSurface } from '@noerd/react/hooks'

const surface = useSurface()
surface.follow({ url: props.urls.import, modal: true }, { size: 'narrow', onClose: () => surface.reload() })
```

## 3. A dialog, or a custom page

```php
final class ReviewAbsence extends Dialog
{
    protected string $resource = AbsenceResource::class;

    protected bool $bulk = true;

    public function description(): string
    {
        return 'Approves an open absence request, or rejects it with a comment.';
    }

    public function handle(Absence $absence, string $decision, ?string $comment, AbsenceReviewService $absenceReviewService): void
    {
        $absenceReviewService->review($absence, $decision, $comment);
        $this->answer(__('The request was decided.'));
    }
}
```

`php artisan noerd:make-dialog ReviewAbsence --resource=absence` writes the class and its YAML. `handle()`
names the fields of the YAML it takes (or `array $data` for all of them), the model type gets the record, a
service type comes from the container. It is `void`: `$this->answer()` tells the person something once (`lines:`
for a password, `file:` for a download, `record:` / `url:` for where to go), `$this->then()` opens the next dialog.
`defaults()` gives the start values, `unavailable()` the reason why it cannot run now.

A step that takes input is a DIALOG (step 1) — the core serves it as a modal, its YAML is its form,
several dialogs chain with `then()`. Only a screen no dialog form can draw (a board, an import
review, a configurator) is a CUSTOM PAGE, opened by `route:` like every page:

```bash
php artisan noerd:make-custom-page import-things --app={app}
```

writes the class `CustomPages\ImportThings`, its YAML `custom/import-things.yml` (`apps:` and
`channels:` only), the page and the line `Route::noerd('{app}/import-things', ImportThings::class)`
with its `use` import (route `{app}.import-things`). What the page does are the methods of the class marked `#[Tool]` —
no write route of its own:

```php
final class ImportThings extends CustomPage
{
    public function __construct(private readonly ThingImportService $thingImportService) {}

    #[Tool('Imports the given rows as things.', confirm: 'Import the rows?', message: 'Things imported.')]
    public function import(#[Input('The rows to import.', rules: ['required'])] array $rows): array
    {
        return ['count' => $this->thingImportService->import($rows)];
    }
}
```

```tsx
import { useState } from 'react'
import PageLayout from '@noerd/react/components/page/PageLayout'
import Button from '@noerd/react/components/ui/Button'
import { useCustomPage, useSurface, type CustomPageProps } from '@noerd/react/hooks'
import { __ } from '@noerd/react/runtime'

export default function ImportThings({ title, custom }: { title: string; custom: CustomPageProps<'import'> }) {
    const surface = useSurface()
    const page = useCustomPage<{ import: { count: number } }>(custom)
    const [rows, setRows] = useState<string[]>([])

    return (
        <PageLayout
            title={title}
            footer={
                <>
                    <Button variant="secondary" type="button" onClick={() => surface.close()}>
                        {__('Cancel')}
                    </Button>
                    {page.import.available && (
                        <Button type="button" loading={page.import.processing} onClick={() => page.import.run({ rows })}>
                            {__('Import')}
                        </Button>
                    )}
                </>
            }
        >
            {/* the screen body */}
        </PageLayout>
    )
}
```

`run()` asks the tool's `confirm`, keeps validation errors by parameter (`errors`) and reads the
page and the pages embedded in it again; a tool the person may not call is not `available`. The
same tool runs over MCP where the custom YAML's `channels:` open it (never over REST).

## 4. Writes, closing, refreshing

- **A write redirects, the middleware answers the frame.** The pages of a resource need nothing:
  every write returns a redirect and flashes its message, and `Frame::answer()` tells a frame where it leads —
  `{"flash": {"message": "Saved"}, "redirect": "/customers/5/edit", "close": false}`, `redirect`
  `null` for a `back()` (stay and read again). After a save the frame follows `redirect` (the form of the stored
  record), after a delete it closes. Record and bulk actions answer the same `{flash, redirect, close}`.
- A write the domain refuses (`ResourceRefusedException`: a changed record, a deletion others
  depend on) is rendered in one place: a frame gets `{message, conflict}` with its status (422, or
  409 for a version conflict), a full page goes back with the reason flashed as `error`. A
  validation error is 422 with the errors in a frame, back with errors on a full page. Never a
  `Frame::active()` branch, a `try/catch` for the refusal or a hand-built JSON answer for it.
- An ended session keeps the page: the person signs in in another tab and saves again, nothing entered is
  lost. The back button of the browser closes the topmost modal.
- After a write in a frame the client reloads every page beneath (`surface.changed()`); never add
  an event, a listener or a polling for that.
- `surface.close()` closes the modal (a full page goes to the fallback URL it is given).
- A write route of your own redirects with `Inertia::flash('message', …)` the same way. When the modal
  is done with the write, it answers a `FrameAnswer` — JSON for a frame, a redirect for a full page:

```php
use Noerd\Http\FrameAnswer;

return FrameAnswer::make(__('Price list created.'), close: true)->respond($request);
```

- The page of such a route sends with `useSetupForm()`: `form.data.name`, `form.set('name', value)`,
  `form.errors.name`, `form.processing`, `form.refusal`, `form.send('post', url)`.

## 5. Picking a record

- A relation field (`type: {x}Relation`, registered with `RelationFieldDefinition::model(listRoute:, detailRoute:, …)`)
  opens the list of `listRoute` with `?select=1` above the form; the list answers the clicked row
  (`id` + `values`) and the field takes it. `scope:` narrows the list by fields of the form.
- From a page: `surface.follow({ url: pickerUrl, modal: true }, { onSelect: (row) => … })` with a
  list URL carrying `select=1`. A picking list offers no checkboxes and no bulk actions.

## 6. Popups inside a modal

A menu, popover, choice list or tooltip inside a modal is a part of `@noerd/react/components/ui`; the
parts and the modal settle the rest, so a page in a modal adds no Escape listener, no focus trap,
no `z-index` layer and no click-outside handler of its own, and never imports `@ui-sdk/*`.

- Escape closes the open popup first, the next press the modal.
- The modal keeps the focus inside its panel but leaves a popup alone, wherever the popup renders;
  keys pressed in a popup never reach a shortcut of the modal or a list inside it.
- A popup shows in the browser's top layer, above the modal — a menu at the bottom of a form is not
  clipped.
- A menu entry that opens a modal runs once the menu has closed:

```tsx
import ActionMenu from '@noerd/react/components/ui/ActionMenu'
import ActionMenuItem from '@noerd/react/components/ui/ActionMenuItem'
import Button from '@noerd/react/components/ui/Button'
import { useSurface, type Link } from '@noerd/react/hooks'
import { __ } from '@noerd/react/runtime'

export default function ThingsMenu({ importLink }: { importLink: Link }) {
    const surface = useSurface()

    function openImport(): void {
        // after the menu closed: no popup stays above the new modal
        setTimeout(() => surface.follow(importLink, { onClose: () => void surface.reload() }))
    }

    return (
        <ActionMenu trigger={({ props }) => <Button {...props}>{__('More')}</Button>}>
            <ActionMenuItem onClick={openImport}>{__('Import')}</ActionMenuItem>
        </ActionMenu>
    )
}
```

## 7. Test

```php
$frame = ['X-Noerd-Frame' => 'modal', 'Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'];

// a tool of the custom page of step 3
$this->post(route('{app}.import-things.tool', ['tool' => 'import']), ['rows' => ['a']], $frame)->assertOk();

// a record page: the redirect, told as data
$this->put("/{app}/things/{$thing->id}", ['record' => ['name' => 'New']], $frame)
    ->assertOk()
    ->assertExactJson(['flash' => ['message' => __('Saved')], 'redirect' => "/{app}/things/{$thing->id}/edit", 'close' => false]);
```

The page itself: `$this->get('/{app}/import-things')->assertInertia(fn($page) => $page->component('{app}/ImportThings'))`.
A page READ into a frame sends `X-Inertia: true` (+ `X-Inertia-Version`) and `X-Noerd-Frame: modal`
and gets the Inertia page object without the shell.
A link the server hands out is asserted as data (`list.rows.0.link`,
`detail.page.actions.0.link.url`). See `noerd-testing`.

## Done when

- [ ] every modal is a route opened by `route:` / a `{url, modal: true}` link — no overlay markup
- [ ] a step with input is a dialog class with its YAML, a screen no form can draw a custom page with tools
- [ ] no `Frame::active()` branch, `try/catch` or hand-built JSON for a write of a resource
- [ ] no event code to refresh the pages beneath
- [ ] menus, popovers and choice lists are parts of `@noerd/react/components/ui` — no own overlay, focus trap or Escape listener
- [ ] HTTP tests cover the full page and the frame answer
