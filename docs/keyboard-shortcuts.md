# Keyboard Shortcuts

People who work in an application all day use the keyboard. noerd brings shortcuts for the steps they repeat most, in
every list and every form:

| Shortcut | What it does | Setting |
|---|---|---|
| `S` | Moves to the search field of a list | `search_focus` |
| `N` | Presses the first button of a list, usually "New …" | `new_entry` |
| `Ctrl` + `Enter` | Saves the form | `save` |
| `Ctrl` + `Backspace` | Deletes the record, after a question | `delete` |

On a Mac, the Cmd key works like Ctrl. `Ctrl` + `S` saves a form too, and so does Enter in a one-line input.

The search field and the buttons of a list show their shortcut. Save and delete work only for a person who may do it.

## Changing a Shortcut

Set the keys in the `config/noerd.php` of your project. They apply to the whole installation, and the hints on the buttons
change along:

```php
'keyboard_shortcuts' => [
    'search_focus' => '/',
    'new_entry' => 'n',
    'save' => 'ctrl+enter',
    'delete' => 'ctrl+backspace',
],
```

Write a shortcut in lowercase, with the modifiers `ctrl`, `shift`, `alt` and `meta` in front: `k`, `/`, `ctrl+k`,
`ctrl+shift+k`.

A shortcut without a modifier does not fire while a person types in a field. The delete shortcut does not either, because
`Ctrl` + `Backspace` deletes a word there.

## A Shortcut for a List Button

The first button in the header of a list answers to `new_entry`. Give any other button its own key with `shortcut:`:

```yaml
# app-configs/sales/lists/customers-list.yml
actions:
  - label: New Customer
    route: sales.customers.create
  - label: Import
    dialog: import_customers
    shortcut: i
```

## A Shortcut on Your Own Page

In a page or a component of your own, bind a key with `useShortcut()`:

```tsx
import { useShortcut } from '@noerd/react/hooks'

useShortcut('e', () => exportPrices())
```

The shortcut works as long as the component is on the page. While a modal is open, only the shortcuts of the topmost modal
react, so `Ctrl` + `Enter` in a modal does not save the form behind it. A listener you add with
`window.addEventListener()` does not know about modals.

The third argument takes two options:

| Option | What it does |
|---|---|
| `enabled` | `false` switches the shortcut off |
| `ignoreEditable` | Whether the shortcut stays silent while the person types; `true` by default for a key without a modifier |

To use a key from the configuration, read it from the page props. Each entry holds the `shortcut` and a `badge`, the text to
show on a button:

```tsx
import { usePage } from '@inertiajs/react'
import { useShortcut } from '@noerd/react/hooks'

type Shortcuts = Record<'search_focus' | 'new_entry' | 'save' | 'delete', { shortcut: string; badge: string }>

const { shortcuts } = usePage<{ app: { shortcuts: Shortcuts } }>().props.app

useShortcut(shortcuts.save.shortcut, () => void submit(), { ignoreEditable: false })
```

For a key of your own in `noerd.keyboard_shortcuts`, `KeyboardShortcutHelper::parse('archive', 'e')` of `Noerd\Helpers`
returns the same pair. The second argument is the default, and the badge follows the computer of the person, such as `⌘+↵`
on a Mac.

## Moving Around

| Where | Keys |
|---|---|
| List | Up and Down move the highlighted row, Enter opens it; Space ticks it in a list with checkboxes, once a row has the focus |
| Search field | Down moves to the first row, Escape leaves the field |
| Form | Tab leads from field to field and skips the buttons, tabs and tiles around them |
| Relation field | Enter opens the record or the list to pick from, Backspace empties the field |
| Tabs of a form | Left, Right, Home and End move between the tabs; in a form with a list among its tabs, Enter then opens the tab |
| Menu or choice list | Up and Down move, Enter chooses, typing jumps to an entry, Escape closes |
| Modal | Escape closes the topmost one, and asks first when it holds unsaved input |

When several lists are on a page, the one under the pointer answers the arrow keys. Keys pressed in an open menu or popover
belong to it, and the first Escape closes only that. A form the person may not save keeps every control within reach of
the Tab key.
