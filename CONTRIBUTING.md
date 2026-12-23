# Contributing to noerd/framework

Thank you for helping. The rules of the code base — architecture, code style, how a framework
feature is added — stand in [`AGENTS.md`](AGENTS.md); this page is the short way in.

## Set up

Work on the package on its own:

```bash
git clone https://github.com/noerd-dev/noerd-php.git
cd noerd-php
composer install
```

Or inside a project, as a git submodule with a Composer path repository. Changes in
`app-modules/noerd` take effect at once:

```bash
git submodule add https://github.com/noerd-dev/noerd-php.git app-modules/noerd
composer config repositories.noerd '{"type": "path", "url": "app-modules/noerd", "options": {"symlink": true}}'
composer require noerd/framework:@dev
php artisan noerd:install
```

## Tests, style and analysis

Run them from the package root:

```bash
composer test               # Pest on Orchestra Testbench, sqlite in memory
vendor/bin/pest tests/Feature/SomeTest.php
composer lint               # Pint, check only
vendor/bin/pint --dirty     # Pint, fix the changed files
composer analyse            # Larastan
```

Inside a host project the suite runs with `php artisan test --compact app-modules/noerd/tests/...`;
every test file binds its test case itself (`uses(Noerd\Tests\TestCase::class);`).

Every change comes with a test. Tests prove mechanics with synthetic layouts and fixtures, never the
current content of a shipped YAML.

## Pull requests

- Never push to `main`. Create a feature branch, push it and open a pull request against `main`.
- CI runs the tests, Pint and Larastan; a pull request is squash-merged once they are green.
- A commit message is one concise sentence describing the change.
- Do not change the dependencies in `composer.json` without agreeing on it first in an issue.
- A change of the public API (see [API stability](#api-stability)) is listed in
  [`CHANGELOG.md`](CHANGELOG.md) under "Unreleased".

## API stability

noerd is in its `0.x` series. The public API is what an application and a module build on:

- the resource classes (`Noerd\Resources\Resource`, `ModelResource`) with their hooks, the
  `ResourceGateway` and the static API of a resource
- actions, dialogs and lookups (`Action`, `Dialog`, `Lookup`), custom pages with their `#[Tool]`
  methods, settings (`Noerd\Settings`) and dashboards (`Noerd\Dashboard`)
- `Route::noerd()`, the hooks of `NoerdModuleServiceProvider` and the registries the
  [documentation](docs/README.md) names
- the traits `NoerdModel` and `BelongsToTenant`
- the test API in `src/Testing/` (`Noerd\Testing\`)
- the YAML schema of the app configs (`resources/schema/app-configs.json`)

Internal is everything marked `@internal`. It may change in any release.

While noerd is at `0.x`, a breaking change of the public API comes only with a new minor version
(`0.2` → `0.3`), never with a patch release, and is listed in the [changelog](CHANGELOG.md).

## Documentation

`docs/` describes the current state only: no upgrade guides, no version history, no "previously".
A changed feature changes its page; a new page is linked from `docs/README.md`. The tests
`DocumentationReferencesTest` and `DocumentationExamplesTest` check that every class, method and
YAML example the pages name exists.

## Security

Never report a vulnerability in a public issue. Follow [`SECURITY.md`](SECURITY.md).
