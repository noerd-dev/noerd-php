# Coding Assistants

Coding assistants such as Claude Code, Cursor, Junie or Copilot write better code when they know the rules of a framework.
noerd ships these rules for [Laravel Boost](https://laravel.com/docs/boost): a guideline with the building blocks and
conventions, and skills with step-by-step instructions for larger tasks.

This page is about the assistant that writes your code. For an assistant that works with the records of your application,
see [MCP](mcp.md).

## Setting It Up

```bash
composer require laravel/boost --dev
php artisan boost:install
php artisan noerd:update
```

`noerd:update` adds noerd to your `boost.json` and renders the rules into the files your assistant reads, such as
`CLAUDE.md` or `.cursor/rules`. The skills go where the assistant looks for them. Every module you install does the same.
After an upgrade, `php artisan noerd:update-all` brings the rules up to the installed version.

> **Note:** Boost rewrites only the block between its markers. Write the rules of your own project outside of it.

## What Your Assistant Gets

| Part | What it is for |
|---|---|
| The guideline | The building blocks, the rules for YAML, tenants, permissions and tests |
| `noerd-list-development` | Lists: columns, filters, bulk actions, views |
| `noerd-detail-development` | Forms: fields, tabs, relations, settings pages |
| `noerd-modal-development` | Dialogs, pickers and pages shown above another page |
| `noerd-module-development` | Apps and modules, their provider, navigation and commands |
| `noerd-testing` | Tests for pages, actions and rules |
| `vendor/noerd/framework/docs/` | This documentation, so that the assistant can look something up offline |

Two commands let the assistant check its own work: `php artisan noerd:lint` finds mistakes in YAML files, and
`php artisan noerd:channels` shows what each channel offers.

## Rules for Your Own Module

A module created with `noerd:make-module` already contains a guideline in `resources/boost/guidelines/core.blade.php`, an
`AGENTS.md` and a `CLAUDE.md`. The install command of the module registers them in the project.

Describe in the guideline what the framework cannot know: what the models mean, which service holds which rule and where an
example stands. Keep it short, and state what to do. Boost renders the file with Blade, so put literal curly braces between
`@verbatim` and `@endverbatim`.

A skill is optional. Create `resources/boost/skills/{name}/SKILL.md` with a front matter that names it:

```markdown
---
name: sales-invoicing
description: Use this skill when creating or changing invoices, their positions or their numbers.
---
```

## Adding a Package by Hand

A package without an install command is added to the `packages` of your `boost.json`:

```json
{
    "packages": ["noerd/framework", "acme/noerd-extras"]
}
```

Then run `php artisan boost:update`. Boost finds a package only when it is installed under `vendor/`.
