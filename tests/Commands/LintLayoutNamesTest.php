<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Lint\ConfigLinter;
use Noerd\Lint\ResourceLayoutLinter;
use Noerd\Models\NoerdSettings;
use Noerd\Resources\ModelResource;
use Noerd\Resources\ResourceRegistry;
use Noerd\Settings\Settings;
use Noerd\Settings\SettingsRegistry;
use Noerd\Tests\TestCase;
use Noerd\Traits\NoerdModel;

uses(TestCase::class, RefreshDatabase::class);

class ZzLintNote extends Model
{
    use NoerdModel;

    protected $table = 'zz_lint_notes';

    protected $guarded = [];
}

class ZzLintNoteResource extends ModelResource
{
    protected string|false|null $listYaml = 'zzlint::zz-lint-notes-list';

    protected string|false|null $detailYaml = 'zzlint::zz-lint-note-detail';

    public static function model(): string
    {
        return ZzLintNote::class;
    }
}

class ZzLintTabbedNoteResource extends ZzLintNoteResource
{
    public function detailLayout(array $layout, array $query, ?string $modelId): array
    {
        return [...$layout, 'tabs' => [...$layout['tabs'], ['number' => 7, 'label' => 'Seven']]];
    }
}

class ZzLintSettings extends Settings
{
    protected ?string $yaml = 'zzlint::zz-lint-settings';

    public function model(): string
    {
        return NoerdSettings::class;
    }
}

class ZzLintTabbedSettings extends ZzLintSettings
{
    public function layout(): array
    {
        return [...parent::layout(), 'tabs' => [['number' => 7, 'label' => 'Seven']]];
    }
}

function zzLintLayout(string $relative, string $yaml): void
{
    File::ensureDirectoryExists(dirname(appConfigsPath("zzlint/{$relative}")));
    putScreenYaml(appConfigsPath("zzlint/{$relative}"), "access: members\n" . $yaml);
    StaticConfigHelper::flushRuntimeCaches();
}

/**
 * @return array<string, string> the messages by location
 */
function zzLayoutErrors(string $resource = ZzLintNoteResource::class): array
{
    app(ResourceRegistry::class)->register($resource, 'zz_lint_note', [
        'plural' => 'zz_lint_notes',
        'label' => 'note',
        'about' => 'A made-up note.',
        'fields' => [
            'title' => ['type' => 'string'],
            'parent_id' => ['type' => 'integer', 'nullable' => true, 'filterable' => true],
            'is_open' => ['type' => 'boolean', 'readOnly' => true],
            'options' => ['type' => 'map', 'nullable' => true],
        ],
        'filters' => ['any_parent_id' => ['type' => 'integer']],
    ]);

    return collect(app(ResourceLayoutLinter::class)->lint())
        ->filter(fn(array $issue): bool => $issue['severity'] === ConfigLinter::ERROR && str_contains($issue['file'], '/zzlint/'))
        ->pluck('message', 'location')
        ->all();
}

beforeEach(function (): void {
    Schema::create('zz_lint_notes', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('tenant_id');
        $table->foreignId('parent_id')->nullable();
        $table->string('title');
    });

    zzLintLayout('lists/zz-lint-notes-list.yml', "columns:\n  - field: title\n");
    zzLintLayout('details/zz-lint-note-detail.yml', "fields:\n  - field: title\n    type: text\n");
});

afterEach(function (): void {
    Schema::dropIfExists('zz_lint_notes');
    File::deleteDirectory(appConfigsPath('zzlint'));
    StaticConfigHelper::flushRuntimeCaches();
});

it('reports what a list names that the resource or its form does not have', function (): void {
    zzLintLayout('lists/zz-lint-notes-list.yml', <<<'YAML'
        reorder: sort
        groupBy: parent_id
        filters:
          - label: Parent
            field: parent_id
            type: number
          - label: Title
            field: title
            type: text
        columns:
          - field: title
            editable: true
          - field: is_open
            editable: true
          - field: zz_missing
          - field: action
        YAML);

    $errors = zzLayoutErrors();

    expect(array_keys($errors))->toEqualCanonicalizing(['zz_missing', 'filters.title', 'groupBy', 'reorder', 'is_open'])
        ->and($errors['zz_missing'])->toContain('declares no field [zz_missing]')
        ->and($errors['filters.title'])->toContain('cannot be filtered by [title]')
        ->and($errors['groupBy'])->toContain('[parent_id], which is no column of the list')
        ->and($errors['reorder'])->toContain('[sort], which the form does not write')
        ->and($errors['is_open'])->toContain('[is_open], which the form does not write');
});

it('checks every view of a list', function (): void {
    zzLintLayout('lists/zz-lint-notes-list--cards.yml', "columns:\n  - field: zz_missing\n");

    expect(array_keys(zzLayoutErrors()))->toBe(['zz_missing']);
});

it('reports a scope the records cannot be tied to', function (): void {
    zzLintLayout('lists/zz-lint-notes-list.yml', <<<'YAML'
        scopes:
          - parent_id
          - field: any_parent_id
            optional: true
          - field: zz_missing
            optional: true
        columns:
          - field: title
        YAML);
    zzLintLayout('details/zz-lint-note-detail.yml', <<<'YAML'
        scopes:
          - parent_id
          - zz_absent
        fields:
          - field: title
            type: text
        YAML);

    expect(array_keys(zzLayoutErrors()))->toBe(['scopes.zz_missing', 'scopes.zz_absent']);
});

it('reports a condition on a field the resource does not have', function (): void {
    zzLintLayout('details/zz-lint-note-detail.yml', <<<'YAML'
        actions:
          - label: Known
            route: noerd.apps
            showIf: is_open
          - label: New
            route: noerd.apps
            showIfNot: id
          - label: Unknown
            route: noerd.apps
            showIf: zz_open
        fields:
          - field: title
            type: text
            showIfNot: options.locked
          - type: block
            fields:
              - field: parent_id
                type: number
                showIf:
                  field: zz_kind
                  value: child
        YAML);

    expect(zzLayoutErrors())->toHaveCount(2)
        ->toHaveKeys(['showIf.zz_kind', 'showIf.zz_open']);
});

it('reports a field on a tab the form does not have, unless the class lays the tabs out itself', function (): void {
    $layout = <<<'YAML'
        tabs:
          - number: 1
            label: One
          - label: Apps
            route: noerd.apps
        fields:
          - field: title
            type: text
          - field: parent_id
            type: number
            tab: 7
          - field: options
            type: text
            tab: 8
            show: false
        YAML;
    zzLintLayout('details/zz-lint-note-detail.yml', $layout);

    expect(zzLayoutErrors())->toBe(['fields[parent_id]' => 'The field stands on tab 7, which `tabs:` does not have — it is not shown.'])
        ->and(zzLayoutErrors(ZzLintTabbedNoteResource::class))->toBe([]);
});

it('reports a settings field on a tab the form does not have, unless the class lays the tabs out itself', function (): void {
    zzLintLayout('settings/zz-lint-settings.yml', "fields:\n  - field: currency\n    type: text\n    tab: 2\n");
    app(SettingsRegistry::class)->register('zz-lint', ZzLintSettings::class);

    expect(array_keys(zzLayoutErrors()))->toBe(['fields[currency]']);

    app(SettingsRegistry::class)->register('zz-lint', ZzLintTabbedSettings::class);

    expect(zzLayoutErrors())->toBe([]);
});
