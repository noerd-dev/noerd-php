<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Lint\ConfigLinter;
use Noerd\Lint\CustomPageLinter;
use Noerd\Lint\StepLinter;
use Noerd\Resources\Action;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Resources\Dialog;
use Noerd\Tests\Support\CustomSheet\CustomPages\ZzMyCorner;
use Noerd\Tests\Support\ResourceNamespace;
use Noerd\Tests\Support\ScreenOnly\Dialogs\ArchiveZzItem;
use Noerd\Tests\Support\ScreenOnly\Resources\ZzScreenItemResource;
use Noerd\Tests\TestCase;

uses(TestCase::class);

/**
 * What the linter says of one class or YAML file.
 *
 * @return Collection<int, array{file: string, location: string, severity: string, message: string}>
 */
function zzStepIssues(string $file): Collection
{
    StaticConfigHelper::flushRuntimeCaches();

    return collect(app(StepLinter::class)->lint([appConfigsPath('zzscreen')]))->where('file', $file)->values();
}

beforeEach(function (): void {
    app(ResourceDirectory::class)->addNamespace('Noerd\\Tests\\Support\\ScreenOnly\\Resources');
});

afterEach(function (): void {
    File::deleteDirectory(appConfigsPath('zzscreen'));
    File::deleteDirectory(storage_path('framework/testing/zz-misplaced-steps'));
    ResourceNamespace::forget('ZzMisplacedSteps\\');
    StaticConfigHelper::flushRuntimeCaches();
});

it('asks for a YAML of the folder dialogs/ with a field the dialog writes', function (string $viewType, array $field, ?string $message): void {
    writeScreenYaml('zzscreen::archive-zz-item-dialog', ['fields' => [$field]], $viewType);

    $issues = zzStepIssues(ArchiveZzItem::class);

    if ($message === null) {
        expect($issues)->toBeEmpty();

        return;
    }

    expect($issues->sole())->toMatchArray(['location' => '$yaml', 'severity' => ConfigLinter::ERROR])
        ->and($issues->sole()['message'])->toContain($message);
})->with([
    'a field it writes' => ['dialog', ['field' => 'reason', 'type' => 'text'], null],
    'a read-only field alone' => ['dialog', ['field' => 'reason', 'type' => 'text', 'readOnly' => true], 'has no field it writes'],
    'a YAML in the folder details/' => ['detail', ['field' => 'reason', 'type' => 'text'], 'is no YAML of the folder dialogs/'],
]);

it('reports a step in the folder of the other kind', function (string $folder, string $class, string $message): void {
    $root = storage_path('framework/testing/zz-misplaced-steps');
    $resource = ZzScreenItemResource::class;
    File::ensureDirectoryExists("{$root}/{$folder}");
    File::put("{$root}/{$folder}/ZzMisplacedStep.php", <<<PHP
        <?php

        namespace ZzMisplacedSteps\\{$folder};

        final class ZzMisplacedStep extends \\{$class}
        {
            protected string \$resource = \\{$resource}::class;

            public function description(): string
            {
                return 'Zz.';
            }

            public function handle(): void {}
        }
        PHP);
    ResourceNamespace::load('ZzMisplacedSteps\\', $root);
    app(ResourceDirectory::class)->addNamespace('ZzMisplacedSteps\\Resources');

    expect(zzStepIssues("ZzMisplacedSteps\\{$folder}\\ZzMisplacedStep")->firstWhere('location', 'class')['message'])->toContain($message);
})->with([
    'an action among the dialogs' => ['Dialogs', Action::class, 'move it to Actions'],
    'a dialog among the actions' => ['Actions', Dialog::class, 'move it to Dialogs'],
]);

it('warns about a `confirm:` on an entry whose class asks itself', function (): void {
    $path = writeScreenYaml('zzscreen::zz-things-list', ['columns' => [['field' => 'action', 'actions' => [
        ['label' => 'Archive', 'dialog' => 'archive_zz_item', 'confirm' => 'Archive it?'],
        ['label' => 'Open', 'route' => 'zz.things.edit', 'confirm' => 'Leave?'],
    ]]]]);

    expect(zzStepIssues($path)->sole())->toMatchArray(['location' => 'columns.0.actions.0.confirm', 'severity' => ConfigLinter::WARNING]);
});

it('reports an `action:` that names a dialog and a `dialog:` that names an action', function (): void {
    $path = writeScreenYaml('zzscreen::zz-thing-detail', ['actions' => [
        ['label' => 'Archive', 'action' => 'archive_zz_item'],
        ['label' => 'Done', 'dialog' => 'mark_zz_item_done'],
        ['label' => 'Greet', 'dialog' => 'greet_zz_item'],
    ]], 'detail');

    expect(zzStepIssues($path)->pluck('severity', 'location')->all())
        ->toBe(['actions.0.action' => ConfigLinter::ERROR, 'actions.1.dialog' => ConfigLinter::ERROR]);
});

it('reports a step under `bulkActions:` that runs on one record at a time', function (): void {
    $path = writeScreenYaml('zzscreen::zz-things-list', ['bulkActions' => [
        ['label' => 'Done', 'action' => 'mark_zz_item_done'],
        ['label' => 'Lost', 'action' => 'mark_zz_item_lost'],
    ]]);

    expect(zzStepIssues($path)->sole())->toMatchArray(['location' => 'bulkActions.1', 'severity' => ConfigLinter::ERROR]);
});

it('reports a writing tool of a page without a record that names no permission', function (string $access, array $locations): void {
    app(ResourceDirectory::class)->addNamespace('Noerd\\Tests\\Support\\CustomSheet\\Resources');
    File::ensureDirectoryExists(appConfigsPath('zzscreen/custom'));
    File::put(appConfigsPath('zzscreen/custom/zz-my-corner.yml'), "access: {$access}\nchannels:\n  - screen\n");

    $issues = collect(app(CustomPageLinter::class)->lint())->where('file', ZzMyCorner::class)->where('severity', ConfigLinter::ERROR);

    expect($issues->pluck('location')->all())->toBe($locations);
})->with([
    'a page of the members' => ['members', ['rename']],
    'a page of the admins' => ['admin', []],
    'a page of the profile area' => ['profile', []],
]);
