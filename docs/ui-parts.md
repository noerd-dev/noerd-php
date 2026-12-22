# UI Parts

When you write a page, a field or a button of the top bar yourself, you do not start from plain HTML. `@noerd/react` brings
the buttons, inputs, menus and popovers that noerd's own screens are made of. They match the look of the application and
handle the keyboard and the focus for you.

You find each part under `@noerd/react/components/ui/{Name}`. This [custom page](custom-pages.md) sends a price list to a
group of customers:

```tsx
// resources/js/noerd/pages/sales/PriceList.tsx
import { useState } from 'react'
import PageLayout from '@noerd/react/components/page/PageLayout'
import Button from '@noerd/react/components/ui/Button'
import ChoiceControl from '@noerd/react/components/ui/ChoiceControl'
import InputLabel from '@noerd/react/components/ui/InputLabel'
import Toggle from '@noerd/react/components/ui/Toggle'
import { useCustomPage, type CustomPageProps } from '@noerd/react/hooks'
import { __ } from '@noerd/react/runtime'

interface Props {
    groups: { value: number; label: string }[]
    custom: CustomPageProps<'send'>
}

export default function PriceList({ groups, custom }: Props) {
    const page = useCustomPage<{ send: unknown }>(custom)
    const [group, setGroup] = useState('')
    const [archive, setArchive] = useState(true)

    return (
        <PageLayout title={__('Send Price List')}>
            <div className="max-w-md space-y-6">
                <div>
                    <InputLabel htmlFor="group" value={__('Customer group')} />
                    <ChoiceControl id="group" value={group} onChange={setGroup} options={groups} emptyLabel="" />
                </div>
                <Toggle value={archive} onChange={setArchive} label={__('Keep a copy')} />
                <Button icon="send" loading={page.send.processing} onClick={() => page.send.run({ group, archive })}>
                    {__('Send')}
                </Button>
            </div>
        </PageLayout>
    )
}
```

All inputs follow the same pattern: you pass a `value`, and `onChange` hands you the new one.

## The Parts

**Buttons and menus**

| Part | What it is |
|---|---|
| `Button` | A button with a `variant`, a `size`, an `icon` and a `loading` state, see [Buttons](#buttons) |
| `ActionMenu`, `ActionMenuItem`, `ActionMenuSeparator` | A dropdown menu, see [Action Menu](#action-menu) |
| `ChoiceMenu` | A button that opens a searchable list, see [Searching Many Choices](#searching-many-choices) |
| `Popover` | A small panel with content of your own, see [Popover](#popover) |
| `TabBar`, `TabBarTab` | A row of tabs, see [Tabs](#tabs) |

**Inputs**

| Part | What it is |
|---|---|
| `TextInput` | A styled text input |
| `InputControl` | An input without a style of its own; a number for `type="number"`, and `onCommit` runs once the person leaves the field |
| `TextArea` | A text area without a style of its own |
| `ChoiceControl` | One choice out of `options`; with more than ten it becomes searchable, except on touch devices |
| `ChoiceMultiple` | Several choices, shown as chips; it calls `onAdd` and `onRemove`, and you change the list |
| `SelectInput` | A plain `<select>` around your own `<option>` elements |
| `Checkbox` | A checkbox with its label as `children` |
| `CheckboxControl` | The box alone, for a label of your own |
| `Toggle` | A switch with a `label` and a `description` |
| `InputLabel`, `InputError` | The label of an input, with an optional `helpText`, and the messages below it |

**Display**

| Part | What it is |
|---|---|
| `Badge` | A small colored label, by `variant` or by the `color` a list YAML uses |
| `colorClasses(name)` of `ui/colors` | The classes of a color the server names, for a `badge`, a `text`, an `icon` or a `tile` |
| `Icon` | An icon by its [name](navigation.md#icons) |
| `AppIcon`, `ApplicationLogo` | The icon of an app and the logo of the installation |
| `HelpTooltip` | A question mark that shows its `text` |
| `Box`, `Title` | A framed area and a heading row |
| `SuccessIndicator`, `ErrorIndicator` | "Saved" next to a button, and the notice that a save was refused |
| `FilePreview` | A PDF or an image beside a form |

`ChoiceControl` takes three more props: `emptyLabel` adds an empty choice with this text, `showUnlisted` keeps a value that
is no longer among the options, and `searchable` turns the search on or off whatever the number of options. Prefer it to
`SelectInput`, which has no search.

`TextInput` and `SelectInput` keep a small distance to what stands above them. A margin class of your own, such as `mt-0`,
replaces it.

## Buttons

```tsx
<Button onClick={save}>{__('Save')}</Button>
<Button variant="secondary" icon="download" onClick={exportPrices}>{__('Export')}</Button>
<Button variant="danger" loading={deleting} onClick={remove}>{__('Delete')}</Button>
<Button variant="icon" icon="x" aria-label={__('Close')} onClick={close} />
```

| Prop | Values |
|---|---|
| `variant` | `primary` (default), `secondary`, `danger`, `pill` for the top bar, `ghost`, `icon` and `control` for a single icon, `bare` without colors |
| `size` | `sm`, `md`, `lg`, `none` without measures; left out, the button follows the [theme](themes.md) of its form |
| `icon` | An icon in front of the text |
| `loading` | `true` shows a spinner and takes no further click |
| `busy` | `true` takes no click either, but shows no spinner |

Inside a `<form>`, a `primary` button submits it. All other variants do nothing on their own. Set `type` to change that.

To ask before something runs, use `ask()`. It shows the question in a dialog of the application:

```tsx
import { ask } from '@noerd/react/runtime'

async function discard(): Promise<void> {
    if (await ask(__('Discard this draft?'), { destructive: true })) {
        setDraft(emptyDraft)
    }
}
```

A tool of a custom page that declares `confirm` asks by itself.

## Tabs

`TabBar` draws the tabs, the panels are yours:

```tsx
const [tab, setTab] = useState('prices')

<TabBar selected={tab} label={__('Sections')} onSelect={setTab}>
    <TabBarTab value="prices" id="tab-prices" aria-controls="panel-prices">{__('Prices')}</TabBarTab>
    <TabBarTab value="history" id="tab-history" aria-controls="panel-history">{__('History')}</TabBarTab>
</TabBar>
<div hidden={tab !== 'prices'} id="panel-prices" role="tabpanel" aria-labelledby="tab-prices">
    <Prices />
</div>
<div hidden={tab !== 'history'} id="panel-history" role="tabpanel" aria-labelledby="tab-history">
    <History />
</div>
```

The arrow keys move between the tabs. With `activation="manual"` they only move the focus, and Enter opens the tab. That
suits a panel that takes time to load.

## Action Menu

An action menu is a dropdown with things to do. The row menu of a list looks the same, but needs no code: you describe it in
the [list YAML](list-view.md).

```tsx
import ActionMenu from '@noerd/react/components/ui/ActionMenu'
import ActionMenuItem from '@noerd/react/components/ui/ActionMenuItem'
import ActionMenuSeparator from '@noerd/react/components/ui/ActionMenuSeparator'
import Button from '@noerd/react/components/ui/Button'

<ActionMenu
    trigger={({ props }) => (
        <Button {...props} variant="secondary">
            {__('Actions')}
        </Button>
    )}
>
    <ActionMenuItem onClick={duplicate}>{__('Duplicate')}</ActionMenuItem>
    <ActionMenuItem href={urls.customers} navigate>
        {__('All Customers')}
    </ActionMenuItem>
    <ActionMenuSeparator />
    <ActionMenuItem onClick={remove}>
        {__('Delete')}
    </ActionMenuItem>
</ActionMenu>
```

The `trigger` draws the element that opens the menu. Spread `props` onto a button and give it no `onClick` of its own. The
trigger also receives `open`, in case the button should look different while the menu is open.

To put a menu on a form of noerd, return it from the prop `actions` of `<NoerdDetail>` (see [Forms](detail-view.md)).

| Prop of `ActionMenu` | Default | What it does |
|---|---|---|
| `trigger` | required | Draws the element that opens the menu |
| `children` | none | The entries, or a function that gets `{ open, close }` and returns them |
| `align` | `right` | The side of the trigger the menu lines up with, `left` or `right` |
| `width` | `w-56` | The width as a Tailwind class |
| `wrapperClass` | `relative inline-block text-left` | The classes of the element around the trigger |

| Prop of `ActionMenuItem` | What it does |
|---|---|
| `onClick` | Runs when the entry is chosen, by mouse or keyboard; the menu closes afterwards |
| `href` | Makes the entry a link |
| `navigate` | Follows the link as an Inertia visit instead of loading the page anew |
| `active` | Marks the current choice in a menu that switches between things |

> **Note:** If an entry opens a modal or asks a question, let the menu close first: `onClick={() => setTimeout(remove)}`.

### Searching Many Choices

A menu with dozens of entries is hard to use. `ChoiceMenu` opens a list with a search field instead:

```tsx
import ChoiceMenu from '@noerd/react/components/ui/ChoiceMenu'

<ChoiceMenu
    choices={customers}
    selected={currentId}
    searchLabel={__('Search customers')}
    onChoose={switchTo}
    trigger={({ props }) => (
        <Button {...props} variant="pill">
            {currentName}
        </Button>
    )}
/>
```

`choices` is a list of `{ value, label }` with text as values, and `onChoose` receives the chosen value. `choice` draws an
entry in your own way, `footer` adds something below the list, such as a link to create a new record, and `placeholder` is
the hint in the search field. `align`, `width` and `wrapperClass` work as on the action menu, but `align` defaults to `left`.

## Popover

A popover shows controls of your own next to a button, for example a small filter form:

```tsx
import Popover from '@noerd/react/components/ui/Popover'

<Popover
    align="right"
    width="w-64"
    panelClass="p-3"
    trigger={({ props }) => (
        <Button {...props} variant="secondary">
            {__('Filter')}
        </Button>
    )}
>
    {({ close }) => (
        <form
            className="space-y-3"
            onSubmit={(event) => {
                event.preventDefault()
                apply(city)
                close()
            }}
        >
            <TextInput value={city} onChange={setCity} aria-label={__('City')} />
            <Button>{__('Apply')}</Button>
        </form>
    )}
</Popover>
```

The trigger works as in the action menu. When the popover opens, the focus moves to its first control.

| Prop | Default | What it does |
|---|---|---|
| `align` | `left` | Lines the panel up with the `left`, `right` or `center` of the trigger |
| `side` | `bottom` | The side it opens on: `bottom`, `top`, `left` or `right` |
| `width` | `w-56` | The width as a Tailwind class |
| `panelClass` | none | Classes of the panel, such as its padding |
| `wrapperClass` | `relative inline-block text-left` | The classes of the element around the trigger |
| `initialFocus` | `auto` | Where the focus goes: `auto`, `content`, `none` or a CSS selector inside the panel |
| `open`, `onOpenChange` | none | Let your page decide whether it is open |

## Popups

Menus, choice lists, popovers and tooltips have some behavior in common. They open above everything else, so neither a
scrolling table nor a modal cuts them off, and they turn to the other side when there is no room. Escape or a click beside
them closes them, and in a modal the first Escape closes only the popup. Keys pressed inside a popup never trigger a
[keyboard shortcut](keyboard-shortcuts.md) of the page.

You get all of this from the parts. An overlay you build yourself has none of it, so use a popover for small things and a
[modal](modal.md) for everything larger.

## What You Can Import

`@noerd/react` publishes a fixed set of files, listed under `exports` in its `package.json`. Any other path does not
resolve.

| Import from | What you find there |
|---|---|
| `@noerd/react/components/ui/…` | The parts of this page |
| `@noerd/react/components/page/PageLayout` | The frame of a page: title, body and footer |
| `@noerd/react/components/EmbeddedPage` | Another page inside yours, such as a list or a form |
| `@noerd/react/components/list/NoerdList` | The [list](list-view.md) |
| `@noerd/react/components/detail/NoerdDetail` | The [form](detail-view.md) |
| `@noerd/react/components/dashboard/NoerdDashboard` | The [dashboard](dashboards.md) |
| `@noerd/react/components/detail/…` | The rich-text editor, and the elements and rows of a [theme](themes.md) |
| `@noerd/react/components/upload/…` | `Dropzone`, `FileInput` and `ImageInput` |
| `@noerd/react/components/setup/SetupPage`, `profile/…`, `auth/…` | The frames of setup, profile and sign-in pages |
| `@noerd/react/components/AppShell` | Banners, app bar and modals, for a layout of your own |
| `@noerd/react/hooks` | The hooks below |
| `@noerd/react/runtime` | The functions below |

### Hooks

| Hook | What it is for |
|---|---|
| `useSurface()` | Open, reload and close pages, see [Modals & Frames](modal.md) |
| `useCustomPage()`, `usePageResources()` | Call the tools and write the records of a [custom page](custom-pages.md) |
| `useField()`, `useRelationField()`, `useRecordForm()` | Read and write the values of a form in a [field of your own](custom-fields.md) |
| `useListContext()` | Read and change the list around a component |
| `useFormat()` | `money(value)` and `amount(value)` write an amount the way the tenant does |
| `useRows(rows, write)` | Edit a table of rows: `add()`, `change()`, `remove()`, `move()`, and `keyOf(index)` as the React key |
| `useDraft(stored)` | State a person edits, which starts over when the server sends another value |
| `useUnsaved(unsaved)` | Ask before the page is left with unsaved input |
| `useSetupForm(initial, surface)` | A form of a setup page that posts to a route of its own |
| `useSearchTerm(answered, search)` | A search field that waits until the person stops typing |
| `usePolling(task, seconds)` | Run something at an interval while the browser tab is visible |
| `useShortcut(shortcut, handler)` | Bind a [key](keyboard-shortcuts.md) |
| `useBesideTabIndex()` | The `tabIndex` of a button beside a field, which the Tab key skips in a form |
| `useLatest(value)` | A ref that always holds the latest value |

A page with Inertia's `useForm()` passes `form.isDirty` to `useUnsaved()` and submits inside `saving(() => form.post(url))`.
Without `saving()` the submit itself would trigger the question.

### Functions

| Function | What it does |
|---|---|
| `__()`, `transChoice()` | [Translate](languages.md) a text |
| `ask(question)` | Ask the person, answers `true` or `false` |
| `flash(text, type)`, `remind(text)` | Show a message that fades, or one that stays until it is closed |
| `postAction(url, data)`, `sendAction(method, url, data)` | Send a step to the server, show its answer and follow its redirect |
| `sendJson(method, url, data)` | Send a request and get the answer as JSON |
| `refusalText(body, status)` | The reason of a refused request, as a text for the person |
| `download(url)` | Save the file an address answers |
| `copyText(text)` | Copy a text to the clipboard |
| `mayLeave()`, `saving()` | Ask about unsaved input, and leave it out for a visit that saves |
| `cx()` | Join class names, with conditions |
| `noerd` | Register components, fields and icons in a project |

The types `FieldProps`, `CellProps`, `NoerdModule` and `NoerdModuleApi` come from `@noerd/react/runtime` as well.
