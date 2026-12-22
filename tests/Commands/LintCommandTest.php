<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Noerd\Contracts\Linter;
use Noerd\Dashboard\Dashboard;
use Noerd\Data\FieldTypeDefinition;
use Noerd\Data\RelationFieldDefinition;
use Noerd\Lint\ConfigLinter;
use Noerd\Models\NoerdApp;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Services\FeatureRegistryService;
use Noerd\Services\FieldTypeRegistryService;
use Noerd\Services\LinterRegistryService;
use Noerd\Services\ListCellRendererRegistryService;
use Noerd\Services\PicklistRegistryService;
use Noerd\Services\RelationFieldRegistryService;
use Noerd\Tests\Support\ResourceNamespace;
use Noerd\Tests\TestCase;
use Symfony\Component\Yaml\Yaml;

uses(TestCase::class, RefreshDatabase::class);

final class ZzRegisteredLinter implements Linter
{
    public function lint(): array
    {
        return [['file' => 'zz.php', 'location' => 'zz', 'severity' => ConfigLinter::ERROR, 'message' => 'zz registered finding']];
    }
}

/**
 * Write a file below the app configs as it stands.
 */
function zzLintFile(string $relative, string $yaml): void
{
    File::ensureDirectoryExists(dirname(appConfigsPath($relative)));
    File::put(appConfigsPath($relative), $yaml);
}

/**
 * Write a screen that names who may use it and every channel, so only what the test is about is found.
 */
function zzLintScreen(string $relative, string $yaml, string $access = "access: members\n"): void
{
    File::ensureDirectoryExists(dirname(appConfigsPath($relative)));
    putScreenYaml(appConfigsPath($relative), $access . $yaml);
}

/**
 * @return Collection<int, array{file: string, location: string, severity: string, message: string}>
 */
function zzLintIssues(): Collection
{
    return collect(app(ConfigLinter::class)->lint([appConfigsPath()]));
}

/**
 * @return list<string>
 */
function zzLintErrors(): array
{
    return zzLintIssues()
        ->where('severity', ConfigLinter::ERROR)
        ->map(fn(array $issue): string => "{$issue['location']}: {$issue['message']}")
        ->values()
        ->all();
}

beforeEach(function (): void {
    $this->lintDir = storage_path('framework/testing/zz-lint-' . getmypid());
    File::deleteDirectory($this->lintDir);
    File::ensureDirectoryExists($this->lintDir . '/app-configs');
    $this->originalBasePath = $this->app->basePath();
    $this->originalConnection = config('database.default');
    $this->app->setBasePath($this->lintDir);

    app(PicklistRegistryService::class)->register('zzLintOptions', fn(): array => []);
});

afterEach(function (): void {
    config(['database.default' => $this->originalConnection]);
    $this->app->setBasePath($this->originalBasePath);
    File::deleteDirectory($this->lintDir);
});

it('reports nothing for a valid list and a valid form', function (): void {
    zzLintScreen('zzlint/lists/zz-list.yml', <<<'YAML'
        title: Zz
        enableBulkDelete: true
        columns:
          - field: name
        YAML);
    zzLintScreen('zzlint/details/zz-detail.yml', <<<'YAML'
        title: Zz
        fields:
          - field: name
            type: text
          - field: status
            type: select
            options:
              picklist: zzLintOptions
          - type: block
            fields:
              - field: note
                type: textarea
        actions: []
        YAML);

    expect(zzLintIssues())->toBeEmpty();
});

it('reports what the schema does not know in every kind of file', function (): void {
    zzLintScreen('zzlint/details/zz-detail.yml', <<<'YAML'
        zzForm: 1
        fields:
          - field: name
            requierd: true
          - type: block
            fields:
              - field: note
                zzField: 1
        positions:
          columns:
            - field: quantity
              width: wide
        YAML);
    zzLintScreen('zzlint/lists/zz-list.yml', <<<'YAML'
        columns:
          - label: No field
          - field: state
            type: badge
            options:
              - value: open
                color: zzpink
        filters:
          - label: Year
            field: year
            type: zzYearly
        YAML);
    zzLintFile('zzlint/navigation.yml', "- title: Zz\n");
    zzLintFile('zzother/navigation.yml', "blocks:\n  - title: Zz\n    zzBlock: 1\n");
    zzLintFile('setup/collections/zz_units.yml', "key: UNITS\ntitle: Zz\nfields:\n  - field: name\n    zzWide: 6\n");

    expect(implode("\n", zzLintErrors()))
        ->toContain('`zzForm` is no key here')
        ->toContain('fields[0].requierd: `requierd` is no key here: did you mean `required`?')
        ->toContain('fields[1].fields[0].zzField: `zzField` is no key here')
        ->toContain('`wide` is none of')
        ->toContain('The key `field` is missing')
        ->toContain('`zzpink` is none of')
        ->toContain('`zzYearly` is none of')
        ->toContain('A list stands where a map is expected')
        ->toContain('`zzBlock` is no key here')
        ->toContain('`zzWide` is no key here')
        ->toContain('key: The key of a collection is its file name in capitals: `ZZ_UNITS`.');
});

it('reports a file that does not parse, and a BOM next to the findings in the rest of the file', function (): void {
    zzLintFile('zzlint/details/zz-broken-detail.yml', "fields:\n  - field: [unclosed\n");
    zzLintScreen('zzlint/lists/zz-list.yml', "columns:\n  - field: a\n    type: zzNoSuchType\n", access: "\xEF\xBB\xBFaccess: members\n");

    expect(implode("\n", zzLintErrors()))
        ->toContain('The YAML cannot be parsed')
        ->toContain('UTF-8 BOM')
        ->toContain('The column type `zzNoSuchType` is unknown');
});

it('reports a screen without a valid rule who may use it', function (): void {
    NoerdApp::query()->create(['title' => 'Zz', 'name' => 'ZZLINT', 'icon' => 'zz', 'route' => 'zz', 'is_active' => true]);
    zzLintScreen('zzlint/details/zz-missing-detail.yml', "fields: []\n", access: '');
    zzLintScreen('zzlint/settings/zz-owner-settings.yml', '', access: "access: owner\n");
    zzLintScreen('zzlint/settings/zz-both-settings.yml', '', access: "apps:\n  - ZZLINT\naccess: members\n");
    zzLintScreen('zzlint/settings/zz-admins-settings.yml', '', access: "apps:\n  - ZZLINT\naccess: admin\n");
    zzLintScreen('zzlint/lists/zz-things-list.yml', "columns: []\n", access: "apps:\n  - ZZLINT\n  - ZZ_NOWHERE\n");
    zzLintScreen('zzlint/lists/zz-things-list--cards.yml', "columns: []\n");
    zzLintScreen('zzlint/dialogs/archive-zz-thing-dialog.yml', "fields: []\n", access: '');

    $errors = zzLintIssues()->where('severity', ConfigLinter::ERROR)->mapWithKeys(fn(array $issue): array => [basename($issue['file']) => $issue['message']]);

    expect($errors->keys()->all())->toEqualCanonicalizing(['zz-both-settings.yml', 'zz-missing-detail.yml', 'zz-owner-settings.yml', 'zz-things-list--cards.yml', 'zz-things-list.yml'])
        ->and($errors['zz-missing-detail.yml'])->toContain('neither `apps:` nor `access:`')
        ->and($errors['zz-owner-settings.yml'])->toContain('`admin`, `members` or `profile`')
        ->and($errors['zz-both-settings.yml'])->toContain('name one of them')
        ->and($errors['zz-things-list.yml'])->toContain('ZZ_NOWHERE')
        ->and($errors['zz-things-list--cards.yml'])->toContain('takes the rule of its list');
});

it('warns about a dashboard that opens another channel than the screen', function (): void {
    zzLintScreen('zzlint/dashboards/zz-dashboard.yml', "channels:\n  - screen\n  - mcp\nsections: []\n");

    expect(zzLintIssues()->sole())->toMatchArray(['location' => 'channels', 'severity' => ConfigLinter::WARNING]);
});

it('reports a field no form can draw', function (): void {
    app(FieldTypeRegistryService::class)->register('zzLintUnbound', FieldTypeDefinition::element('zz::unbound')->unbound());
    app(FieldTypeRegistryService::class)->register('zzLintBound', FieldTypeDefinition::element('zz::bound'));
    zzLintScreen('zzlint/details/zz-detail.yml', <<<'YAML'
        fields:
          - type: zzLintUnbound
          - type: zzLintBound
          - field: owner_id
            type: zzUnknownRelation
        YAML);

    expect(zzLintErrors())->toBe([
        'fields[1]: The field has no `field`.',
        'fields[owner_id]: The relation type `zzUnknownRelation` is not registered — rendering throws.',
    ]);
});

it('warns about what is most likely a mistake', function (): void {
    app(RelationFieldRegistryService::class)->register('zzLooseRelation', new RelationFieldDefinition('noerd.apps'));
    app(RelationFieldRegistryService::class)->register('zzCheckedRelation', new RelationFieldDefinition('noerd.apps', modelClass: NoerdApp::class));
    zzLintScreen('zzlint/details/zz-detail.yml', <<<'YAML'
        fields:
          - field: when
            type: zzUnknownType
          - field: code
            type: text
            readOnly: true
            required: true
          - field: loose_id
            type: zzLooseRelation
          - field: checked_id
            type: zzCheckedRelation
          - field: tags
            type: select
            options: [a, b]
        YAML);

    $warnings = zzLintIssues()->where('severity', ConfigLinter::WARNING)->pluck('message', 'location');

    expect($warnings->keys()->all())->toEqualCanonicalizing(['', 'fields[when]', 'fields[code]', 'fields[loose_id]'])
        ->and($warnings[''])->toContain('Flow-style YAML')
        ->and($warnings['fields[when]'])->toContain('`zzUnknownType` is not registered')
        ->and($warnings['fields[code]'])->toContain('readOnly AND required')
        ->and($warnings['fields[loose_id]'])->toContain('`zzLooseRelation` names no `modelClass`');
});

it('reports an unknown column type in every spelling YAML allows', function (): void {
    zzLintScreen('zzlint/lists/zz-list.yml', "columns:\r\n  - {field: a, type: zzFlow}\r\n  - field: b\r\n    \"type\": zzQuoted\r\n  - field: c\r\n    type:\tzzTabbed\r\n  - field: d\r\n    type: boolCheck\r\n");

    $locations = zzLintIssues()->where('severity', ConfigLinter::ERROR)->filter(fn(array $issue): bool => str_contains($issue['message'], 'The column type'))->pluck('location');

    expect($locations->all())->toBe(['columns[a]', 'columns[b]', 'columns[c]']);
});

it('judges what `openRecord:` names', function (mixed $openRecord, ?string $error): void {
    zzLintScreen('zzlint/lists/zz-list.yml', Yaml::dump(['openRecord' => $openRecord, 'columns' => [['field' => 'name']]], 6, 2));

    $error === null
        ? expect(zzLintErrors())->toBe([])
        : expect(implode("\n", zzLintErrors()))->toContain($error);
})->with([
    'nothing opens' => [false, null],
    'the record on a page' => [['as' => 'show', 'in' => 'page'], null],
    'neither the record nor a target' => ['somewhere', 'openRecord: '],
    'a page of the record that does not exist' => [['as' => 'zzpage'], '`zzpage` is none of `edit`, `show`'],
    'the record and a target' => [['as' => 'show', 'route' => 'noerd.apps'], 'not both'],
    'arguments without a target' => [['arguments' => ['id' => '$id']], 'belongs to a target'],
]);

it('reports the bulk delete written as a bulk action', function (): void {
    zzLintScreen('zzlint/lists/zz-list.yml', "bulkActions:\n  - label: Delete\n    action: delete_selected\ncolumns:\n  - field: name\n");

    expect(zzLintErrors())->toHaveCount(1)
        ->and(zzLintErrors()[0])->toStartWith('bulkActions[0]: ')->toContain('enableBulkDelete: true');
});

it('reports an icon that is neither a Lucide icon nor a registered one', function (): void {
    zzLintFile('zzlint/navigation.yml', <<<'YAML'
        blocks:
          - title: Zz
            entries:
              - title: Known
                url: https://noerd.dev
                icon: users
              - title: Registered
                url: https://noerd.dev
                icon: zz::icons.app
              - title: Unknown
                url: https://noerd.dev
                icon: zz-no-such-icon
        YAML);

    expect(zzLintErrors())->toHaveCount(1)
        ->and(zzLintErrors()[0])->toContain('The icon `zz-no-such-icon` is no Lucide icon');
});

describe('routes', function (): void {
    it('reports a navigation entry whose route is not registered', function (): void {
        app(FeatureRegistryService::class)->register('zzLintOff', fn(): bool => false);
        app(FeatureRegistryService::class)->register('zzLintOn', fn(): bool => true);
        zzLintFile('zzlint/navigation.yml', <<<'YAML'
            blocks:
              - title: Zz
                entries:
                  - title: Fine
                    route: noerd.apps
                    newRoute: zz.missing.create
                  - title: Missing
                    route: zz.missing
                  - title: Behind a feature that is off
                    route: zz.missing.off
                    showIfFeature: zzLintOff
                  - title: Behind a feature that is on
                    route: zz.missing.on
                    showIfFeature: zzLintOn
                  - title: Behind a feature nobody registered
                    route: noerd.apps
                    showIfFeature: zzLintNowhere
              - title: A block that is a link
                route: zz.missing.block
              - title: External
                entries:
                  - title: Docs
                    url: https://noerd.dev
            YAML);

        expect(zzLintIssues()->pluck('severity', 'location')->all())->toEqualCanonicalizing([
            'blocks.0.entries.0.newRoute' => ConfigLinter::ERROR,
            'blocks.0.entries.1.route' => ConfigLinter::ERROR,
            'blocks.0.entries.3.route' => ConfigLinter::ERROR,
            'blocks.0.entries.4.showIfFeature' => ConfigLinter::WARNING,
            'blocks.1.route' => ConfigLinter::ERROR,
        ]);
    });

    it('reports a relation tile that opens nothing or counts nothing', function (): void {
        zzLintScreen('zzlint/details/zz-detail.yml', <<<'YAML'
            relations:
              - label: Related
                icon: users
                route: noerd.apps
                arguments:
                  owner_id: $modelId
                relation: related
                showIf: is_company
              - label: Unregistered
                route: zz.missing.tile
              - label: Unlinked
                relation: related
              - label: Counted twice
                route: noerd.apps
                count:
                  resource: noerd_user
                  lookup: zz_lookup
            YAML);

        expect(implode("\n", zzLintErrors()))
            ->not->toContain('relations[0]')
            ->toContain('relations[1]: The route `zz.missing.tile` is not registered — the relation tile is not shown.')
            ->toContain('relations[2]: A relation tile opens its page by `route:`')
            ->toContain('relations[3].count: `count:` names a `lookup:` or a `resource:`, never both.');
    });

    it('reports an unregistered route on every button, link, tab and card', function (): void {
        zzLintScreen('zzlint/lists/zz-list.yml', <<<'YAML'
            actions:
              - label: Header
                route: zz.missing.header
            bulkActions:
              - label: Bulk
                route: zz.missing.bulk
            columns:
              - field: name
                route: zz.missing.link
              - field: action
                actions:
                  - label: Open
                    route: zz.missing.row
            YAML);
        zzLintScreen('zzlint/details/zz-detail.yml', <<<'YAML'
            tabs:
              - label: Elsewhere
                route: zz.missing.tab
            actions:
              - label: Button
                route: zz.missing.button
            YAML);
        zzLintScreen('zzlint/dashboards/zz-dashboard.yml', <<<'YAML'
            channels:
              - screen
            sections:
              - title: Start
                actions:
                  - label: New
                    route: zz.missing.action
                cards:
                  - title: Things
                    route: zz.missing.card
            YAML);

        preg_match_all('/^(\S+): The route `zz\.missing\.(\w+)` is not registered/m', implode("\n", zzLintErrors()), $matches);

        expect(array_combine($matches[2], $matches[1]))->toEqualCanonicalizing([
            'header' => 'actions[0]',
            'bulk' => 'bulkActions[0]',
            'link' => 'columns[0]',
            'row' => 'columns[1].actions[0]',
            'tab' => 'tabs[0]',
            'button' => 'actions[0]',
            'action' => 'sections[0].actions[0]',
            'card' => 'sections[0].cards[0]',
        ]);
    });
});

describe('sources', function (): void {
    it('reports a picklist, resource or cell of a list nobody registered', function (): void {
        app(ListCellRendererRegistryService::class)->register('zzShout', 'zz::shout');
        zzLintScreen('zzlint/lists/zz-list.yml', <<<'YAML'
            columns:
              - field: name
                cell: zzShout
              - field: amount
                cell: zzWhisper
              - field: status
                options:
                  picklist: zzMissingColumnOptions
            filters:
              - label: Known
                field: known
                type: picklist
                options:
                  picklist: zzLintOptions
              - label: Status
                field: status
                type: picklist
                options:
                  picklist: zzMissingFilterOptions
              - label: Tenant
                field: tenant_id
                type: resource
                resource: noerd_user
              - label: Owner
                field: owner_id
                type: resource
                resource: zz_missing_owner
              - label: Nothing
                field: nothing_id
                type: resource
            YAML);

        expect(zzLintErrors())->toBe([
            'columns[amount].cell: The cell `zzWhisper` is not registered — the column is drawn by its type.',
            'columns[status].options: The picklist `zzMissingColumnOptions` is not registered — there is nothing to choose.',
            'filters[status].options: The picklist `zzMissingFilterOptions` is not registered — there is nothing to choose.',
            'filters[owner_id].resource: No resource [zz_missing_owner] exists.',
            'filters[nothing_id].resource: No resource [] exists.',
        ]);
    });

    it('reports them in a block, a pickMany, the arguments of a button, the position columns and a dialog', function (): void {
        zzLintScreen('zzlint/details/zz-detail.yml', <<<'YAML'
            actions:
              - label: Known
                route: noerd.apps
                arguments:
                  resource: noerd_tenant
              - label: Missing
                route: noerd.apps
                arguments:
                  resource: zz_missing_argument
            fields:
              - type: block
                fields:
                  - field: kind
                    type: select
                    options:
                      picklist: zzMissingInBlock
              - field: known_ids
                type: pickMany
                resource: noerd_user
              - field: user_ids
                type: pickMany
                resource: zz_missing_user
            positions:
              columns:
                - field: unit
                  type: select
                  options:
                    picklist: zzMissingUnits
            YAML);
        zzLintScreen('zzlint/dialogs/zz-dialog.yml', <<<'YAML'
            fields:
              - field: kind
                type: select
                options:
                  picklist: zzMissingInDialog
            YAML, access: '');

        expect(zzLintErrors())->toEqualCanonicalizing([
            'actions[1].arguments.resource: No resource [zz_missing_argument] exists.',
            'fields[0].fields[kind].options: The picklist `zzMissingInBlock` is not registered — there is nothing to choose.',
            'fields[user_ids].resource: No resource [zz_missing_user] exists.',
            'positions.columns[unit].options: The picklist `zzMissingUnits` is not registered — there is nothing to choose.',
            'fields[kind].options: The picklist `zzMissingInDialog` is not registered — there is nothing to choose.',
        ]);
    });

    it('reports what a card counts and nobody answers', function (): void {
        zzLintScreen('zzlint/dashboards/zz-dashboard.yml', <<<'YAML'
            channels:
              - screen
            sections:
              - title: Zz
                cards:
                  - title: Resource
                    route: noerd.apps
                    count:
                      resource: zz_missing_card
                  - title: Lookup
                    route: noerd.apps
                    count:
                      lookup: zz_missing_lookup
                  - title: Filter
                    route: noerd.apps
                    count:
                      resource: noerd_user
                      filters:
                        zz_missing_filter: 1
            YAML);

        expect(zzLintErrors())->toBe([
            'sections[0].cards[0].count: No resource [zz_missing_card] exists.',
            'sections[0].cards[1].count: There is no lookup `zz_missing_lookup` — nothing is shown.',
            'sections[0].cards[2].count.filters: The resource `noerd_user` cannot be filtered by `zz_missing_filter` — it would count every row.',
        ]);
    });

    it('takes a name only where the core reads it as a source', function (): void {
        zzLintScreen('zzlint/details/zz-detail.yml', <<<'YAML'
            fields:
              - field: user_ids
                type: pickMany
                resource: noerd_user
                filters:
                  cell: $cell
                  resource: $kind
                default:
                  options:
                    picklist: zzText
              - field: letter
                type: richText
                placeholders:
                  resource: Resource
            tabs:
              - label: History
                route: noerd.apps
                arguments:
                  resource: $resource_key
                  cell: a1
            YAML);

        expect(zzLintErrors())->toBe([]);
    });

    it('reports a PHP class as a value and names the resource key to write', function (): void {
        zzLintScreen('zzlint/details/zz-detail.yml', <<<'YAML'
            description: |
              modelClass: Noerd\Models\NoerdTenant
            actions:
              - label: Notes
                route: noerd.apps
                arguments:
                  modelClass: 'Noerd\Models\NoerdTenant'
              - label: Other
                route: noerd.apps
                arguments:
                  modelClass: Noerd\Helpers\LayoutFields
            YAML);

        expect(zzLintErrors())->toHaveCount(2)
            ->and(zzLintErrors()[0])->toStartWith('modelClass (line 8): ')->toContain('write `noerd_tenant`')
            ->and(zzLintErrors()[1])->toContain('[Noerd\Helpers\LayoutFields] has no resource');
    });

    it('reports the misspelt key of a setup collection and only notes one no file defines', function (): void {
        zzLintFile('setup/collections/zz_countries.yml', "key: ZZ_COUNTRIES\ntitle: Country\nfields:\n  - field: name\n");
        zzLintScreen('zzlint/details/zz-detail.yml', <<<'YAML'
            fields:
              - field: country
                type: select
                options:
                  collection: ZZ_COUNTRIES
              - field: origin
                type: select
                options:
                  collection: ZZ_COUNTRYS
              - field: target
                type: select
                options:
                  collection: zz_countries
              - field: template
                type: select
                options:
                  collection: ZZ_LETTER_TEMPLATES
            YAML);

        expect(zzLintErrors())->toBe([
            'fields[origin].options: There is no setup collection `ZZ_COUNTRYS` — did you mean `ZZ_COUNTRIES`?',
            'fields[target].options: There is no setup collection `zz_countries` — did you mean `ZZ_COUNTRIES`?',
        ]);

        $this->artisan('noerd:lint')->expectsOutputToContain('ZZ_LETTER_TEMPLATES');
    });
});

describe('noerd:lint', function (): void {
    it('fails on errors, and on warnings only with --strict', function (): void {
        zzLintScreen('zzlint/details/zz-detail.yml', "fields:\n  - field: when\n    type: zzUnknownType\n");

        $this->artisan('noerd:lint')->assertSuccessful();
        $this->artisan('noerd:lint', ['--strict' => true])->assertFailed();

        zzLintScreen('zzlint/details/zz-other-detail.yml', "fields:\n  - field: owner_id\n    type: zzUnknownRelation\n");

        $this->artisan('noerd:lint')->assertFailed();
    });

    it('checks the local modules unless --project-only, and every --path', function (): void {
        File::ensureDirectoryExists(base_path('app-modules/zzmod/app-configs/zzmod/lists'));
        putScreenYaml(base_path('app-modules/zzmod/app-configs/zzmod/lists/zz-list.yml'), "access: members\ncolumns:\n  - field: a\n    type: zzOfModule\n");

        $this->artisan('noerd:lint')->expectsOutputToContain('zzOfModule')->assertFailed();
        $this->artisan('noerd:lint', ['--project-only' => true])->assertSuccessful();
        $this->artisan('noerd:lint', ['--project-only' => true, '--path' => ['app-modules/zzmod/app-configs']])->expectsOutputToContain('zzOfModule')->assertFailed();
    });

    it('runs the linters modules register', function (): void {
        app(LinterRegistryService::class)->register(ZzRegisteredLinter::class);

        $this->artisan('noerd:lint')->expectsOutputToContain('zz registered finding')->assertFailed();
    });

    it('reports a dashboard without a YAML', function (): void {
        File::ensureDirectoryExists($this->lintDir . '/src/Dashboards');
        File::put($this->lintDir . '/src/Dashboards/ZzLostDashboard.php', sprintf("<?php\n\nnamespace ZzLostModule\\Dashboards;\n\nfinal class ZzLostDashboard extends \\%s {}\n", Dashboard::class));
        ResourceNamespace::load('ZzLostModule\\', $this->lintDir . '/src');
        app(ResourceDirectory::class)->addNamespace('ZzLostModule\\Resources');

        $this->artisan('noerd:lint')->expectsOutputToContain('zz-lost-dashboard.yml')->assertFailed()->run();

        ResourceNamespace::forget('ZzLostModule\\');
    });

    it('says that the checks reading the database were skipped while it cannot be reached', function (): void {
        $this->artisan('noerd:lint')->doesntExpectOutputToContain('The database cannot be reached')->run();

        config(['database.connections.zz_unreachable' => ['driver' => 'sqlite', 'database' => $this->lintDir . '/no-such-folder/database.sqlite'], 'database.default' => 'zz_unreachable']);
        DB::purge('zz_unreachable');

        $this->artisan('noerd:lint', ['--strict' => true])
            ->expectsOutputToContain('the checks that read it were skipped')
            ->assertFailed()
            ->run();
    });
});
