# Noerd Documentation

noerd is a Laravel package for business software. You describe a type of record once, with a PHP class and two YAML
files, and get its list, its form, a REST API and tools for AI assistants.

New here? Read the [Introduction](introduction.md), [install noerd](installation.md) and [create an app](make-app.md).
You can read the same pages at [noerd.dev/docs](https://noerd.dev/docs).

## Getting Started

- [Introduction](introduction.md): what noerd is and how its parts fit together
- [Installation](installation.md): from an empty folder to the first sign-in
- [Create an App](make-app.md): an app with its first list, in a few minutes
- [Directory Structure](structure.md): where everything lies, in a project and in a module
- [Configuration](configuration.md): every setting of `config/noerd.php`
- [Frontend](frontend.md): the entry file, the stylesheet and the build
- [Deployment](deployment.md): what a server needs

## Resources

- [Resources](resources.md): a type of record with its fields and rules
- [Using Resources in Code](using-resources.md): read and write records from PHP
- [Actions, Dialogs & Lookups](actions.md): steps beyond create, update and delete
- [Relation Forms](relation-forms.md): edit a related record in the same form

## Screens

- [Pages & Routes](pages.md): one route line per class, and the pages behind it
- [List View](list-view.md): columns, row menu, bulk actions, totals and views
- [Search, Filters & Sorting](list-filters.md): how people find records
- [Detail View](detail-view.md): the form with its tabs, buttons and tiles
- [Field Types](field-types.md): every type of field with its options
- [Relation & Custom Fields](custom-fields.md): pick related records and write your own fields
- [Settings Pages](settings-page.md): the settings of a tenant
- [Dashboards](dashboards.md): the start page of an app
- [Custom Pages](custom-pages.md): pages you draw yourself
- [Modals & Frames](modal.md): a page shown above another one
- [Setup Collections](setup-collections.md): small tables a tenant maintains, such as countries or units

## AI & API

- [MCP](mcp.md): people work with your application from Claude and other assistants
- [AI Agents](agents.md): agents of your own that work with the records
- [REST API](rest-api.md): the records over HTTP
- [Coding Assistants](coding-assistants.md): the guidelines and skills for Laravel Boost

## Interface

- [Navigation](navigation.md): the sidebar of an app
- [Top Bar & Shell](shell.md): buttons in the top bar and other places around a page
- [UI Parts](ui-parts.md): the buttons, inputs and menus for pages of your own
- [Keyboard Shortcuts](keyboard-shortcuts.md): the keys of lists and forms
- [Themes](themes.md): the look of the forms
- [Brand](brand.md): colors, logo and sign-in page
- [Languages](languages.md): translations and texts in several languages
- [Currency, Numbers & Dates](formatting.md): how values are written

## Access & Tenants

- [Authentication](auth.md): signing in, and protecting routes of your own
- [Access & Channels](access.md): who may use a screen, and where it exists
- [Permissions](permissions.md): what a person may do with the records
- [Users & Memberships](users.md): accounts, super admins and signing in as another person
- [Tenants](tenants.md): one installation for several companies

## Modules

- [Creating Modules](creating-modules.md): an app as a Composer package
- [Install & Update Commands](module-commands.md): how a module gets into a project
- [Extending Other Modules](extending.md): add to a module without changing it
- [Testing](testing.md): the test helpers, for modules and projects

## Reference

- [Commands](commands.md): every Artisan command with its options
