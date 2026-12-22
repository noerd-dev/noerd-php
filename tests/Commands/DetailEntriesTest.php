<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Noerd\Tests\Support\ZzAppConfigsWriter;
use Noerd\Tests\TestCase;
use Symfony\Component\Yaml\Yaml;

uses(TestCase::class);

beforeEach(function (): void {
    $this->writer = new ZzAppConfigsWriter();
    $this->putDetail = fn(string $app, string $yaml): string => ($this->putYaml)("{$app}/details/zz-person-detail.yml", $yaml);
    $this->putYaml = function (string $file, string $yaml): string {
        File::ensureDirectoryExists(dirname(appConfigsPath($file)));
        File::put(appConfigsPath($file), $yaml);

        return appConfigsPath($file);
    };
    $this->addTiles = fn() => $this->writer->ensureDetailRelations('zz-person-detail', [
        ['key' => 'zz.messages', 'route' => 'zz.messages.index', 'arguments' => ['employeeId' => '$modelId'], 'count' => ['lookup' => 'zz_message_count', 'arguments' => ['channel' => 'sms']]],
        ['key' => 'zz.invoices', 'route' => 'zz.invoices.index'],
    ]);
});

afterEach(function (): void {
    File::deleteDirectory(appConfigsPath('zz-staff'));
    File::deleteDirectory(appConfigsPath('zz-books'));
});

describe('ensureDetailRelations()', function (): void {
    it('adds the tiles once and keeps the text of the project', function (string $before, string $after): void {
        $detail = ($this->putDetail)('zz-staff', $before);

        ($this->addTiles)();
        ($this->addTiles)();

        expect(File::get($detail))->toBe($after);
    })->with([
        'behind the last tile' => [
            "title: Person\nrelations:\n  # The tiles of the form.\n  - label: Absences # kept\n    route: zz.absences.index\n\nfields:\n  - field: name\n",
            "title: Person\nrelations:\n  # The tiles of the form.\n  - label: Absences # kept\n    route: zz.absences.index\n  - key: zz.messages\n    route: zz.messages.index\n    arguments:\n      employeeId: \$modelId\n    count:\n      lookup: zz_message_count\n      arguments:\n        channel: sms\n  - key: zz.invoices\n    route: zz.invoices.index\n\nfields:\n  - field: name\n",
        ],
        'without indentation' => [
            "relations:\n- label: Absences\n  route: zz.absences.index\nfields:\n- field: name\n",
            "relations:\n- label: Absences\n  route: zz.absences.index\n- key: zz.messages\n  route: zz.messages.index\n  arguments:\n    employeeId: \$modelId\n  count:\n    lookup: zz_message_count\n    arguments:\n      channel: sms\n- key: zz.invoices\n  route: zz.invoices.index\nfields:\n- field: name\n",
        ],
        'without a commented-out one' => [
            "relations:\n  #- key: zz.messages\n  #  label: Messages\n",
            "relations:\n  #- key: zz.messages\n  #  label: Messages\n  - key: zz.invoices\n    route: zz.invoices.index\n",
        ],
    ]);

    it('adds the tiles to the form in every app that holds a copy', function (): void {
        $copies = [($this->putDetail)('zz-staff', "fields:\n  - field: name\n"), ($this->putDetail)('zz-books', "fields:\n  - field: name\n")];

        ($this->addTiles)();

        foreach ($copies as $copy) {
            expect(array_column(Yaml::parseFile($copy)['relations'], 'key'))->toBe(['zz.messages', 'zz.invoices']);
        }
    });

    it('warns about a form that does not parse and leaves it alone', function (): void {
        $yaml = "title: Person\nrelations:\n  - label: Absences\n   route: [\n";
        $detail = ($this->putDetail)('zz-staff', $yaml);

        ($this->addTiles)();

        expect(File::get($detail))->toBe($yaml)
            ->and($this->writer->printed())->toContain('does not parse');
    });

    it('warns when no app holds the form', function (): void {
        ($this->addTiles)();

        expect($this->writer->printed())->toContain('zz-person-detail.yml not found');
    });
});

it('adds the other entries of a form once, matched by step, label and field', function (string $method, array $entries, string $before, string $after): void {
    $detail = ($this->putDetail)('zz-staff', $before);

    $this->writer->{$method}('zz-person-detail', $entries);
    $this->writer->{$method}('zz-person-detail', $entries);

    expect(File::get($detail))->toBe($after);
})->with([
    'buttons, in a block above the fields' => [
        'ensureDetailActions',
        [['label' => 'Invite', 'action' => 'zz_invite', 'showIf' => 'true'], ['label' => 'Grant access', 'dialog' => 'zz_grant_access'], ['label' => 'Balance', 'lookup' => 'zz_balance']],
        "title: Person\nfields:\n  - field: name\n",
        "title: Person\nactions:\n  - label: Invite\n    action: zz_invite\n    showIf: 'true'\n  - label: Grant access\n    dialog: zz_grant_access\n  - label: Balance\n    lookup: zz_balance\nfields:\n  - field: name\n",
    ],
    'a tab' => [
        'ensureDetailTabs',
        [['number' => 2, 'label' => 'Payroll']],
        "tabs:\n  - number: 1\n    label: Person\nfields:\n  - field: name\n",
        "tabs:\n  - number: 1\n    label: Person\n  - number: 2\n    label: Payroll\nfields:\n  - field: name\n",
    ],
    'a tab called like a field' => [
        'ensureDetailTabs',
        [['number' => 2, 'label' => 'Payroll']],
        "tabs:\n  - number: 1\n    label: Person\nfields:\n  - field: payroll\n    label: Payroll\n",
        "tabs:\n  - number: 1\n    label: Person\n  - number: 2\n    label: Payroll\nfields:\n  - field: payroll\n    label: Payroll\n",
    ],
    'no tab of a block that is commented out' => [
        'ensureDetailTabs',
        [['number' => 2, 'label' => 'Payroll']],
        "#tabs:\n#  - number: 2\n#    label: Payroll\nfields:\n  - field: name\n",
        "#tabs:\n#  - number: 2\n#    label: Payroll\nfields:\n  - field: name\n",
    ],
    'fields, without a commented-out one' => [
        'ensureDetailFields',
        [['field' => 'zz_status', 'readOnly' => true], ['field' => 'zz_login', 'readOnly' => true]],
        "fields:\n  - field: name\n  #- field: zz_status\n",
        "fields:\n  - field: name\n  #- field: zz_status\n  - field: zz_login\n    readOnly: true\n",
    ],
]);

it('adds a column to a list once, before the row menu', function (): void {
    $list = ($this->putYaml)('zz-staff/lists/zz-persons-list.yml', "columns:\n  - field: name\n  - field: action\n    actions:\n      - action: zz_open\n");

    $this->writer->ensureListColumns('zz-persons-list', [['field' => 'zz_status', 'label' => 'Status']]);
    $this->writer->ensureListColumns('zz-persons-list', [['field' => 'zz_status', 'label' => 'Status']]);

    expect(File::get($list))->toBe("columns:\n  - field: name\n  - field: zz_status\n    label: Status\n  - field: action\n    actions:\n      - action: zz_open\n");
});
