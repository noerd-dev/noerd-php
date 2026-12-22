<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Noerd\Services\PicklistRegistryService;
use Noerd\Services\YamlSchemaService;
use Noerd\Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    $this->yamlSchemaService = new YamlSchemaService();
    $this->folder = storage_path('framework/testing/zz-schema-' . getmypid());
});

afterEach(function (): void {
    File::deleteDirectory($this->folder);
});

it('names what a field may not say, with the key that was meant', function (array $field, string $location, string $message): void {
    expect($this->yamlSchemaService->validate('detail', ['fields' => [['type' => 'block', 'fields' => [$field]]]]))
        ->toBe([['location' => "fields[0].fields[0].{$location}", 'message' => $message]]);
})->with([
    'a typo' => [['field' => 'title', 'requierd' => true], 'requierd', '`requierd` is no key here: did you mean `required`?'],
    'a key nobody reads' => [['field' => 'title', 'zzWhatever' => 1], 'zzWhatever', '`zzWhatever` is no key here.'],
    'a value of the wrong kind' => [['field' => 'title', 'span' => 'wide'], 'span', '`wide` stands where a whole number is expected.'],
    'a value out of range' => [['field' => 'title', 'span' => 13], 'span', '`13` is not between 1 and 12.'],
    'a value that is no choice' => [['field' => 'title', 'format' => 'iban'], 'format', '`iban` is none of `email`, `url`, `uuid`, `integer`, `time`.'],
]);

it('accepts the choices of a field as rows, as a picklist and as a setup collection', function (mixed $options, bool $valid): void {
    expect($this->yamlSchemaService->validate('detail', ['fields' => [['field' => 'state', 'options' => $options]]]) === [])->toBe($valid);
})->with([
    'rows' => [[['value' => 1, 'label' => 'One'], 'two'], true],
    'a picklist' => [['picklist' => 'units'], true],
    'a collection' => [['collection' => 'COUNTRIES', 'label' => 'name', 'value' => 'code'], true],
    'a map of labels' => [['open' => 'Open'], false],
    'a text' => ['units', false],
]);

it('takes the keys a module adds for its field types', function (): void {
    $layout = ['fields' => [['field' => 'stage', 'zzSource' => 'left']]];

    expect($this->yamlSchemaService->validate('detail', $layout))->toHaveCount(1);

    $this->yamlSchemaService->extend('field', ['zzSource' => ['enum' => ['left', 'right']]]);

    expect($this->yamlSchemaService->validate('detail', $layout))->toBe([])
        ->and($this->yamlSchemaService->validate('settings', ['fields' => [['field' => 'stage', 'zzSource' => 'up']]]))->toHaveCount(1)
        ->and($this->yamlSchemaService->schema('detail')['$defs']['field']['properties'])->toHaveKey('zzSource');
});

it('tells the kind of a file by its folder', function (string $file, ?string $kind): void {
    expect($this->yamlSchemaService->kindOf($file))->toBe($kind);
})->with([
    'a list' => ['crm/lists/leads-list.yml', 'list'],
    'a form' => ['crm/details/lead-detail.yml', 'detail'],
    'a navigation' => ['crm/navigation.yml', 'navigation'],
    'a setup collection' => ['setup/collections/units.yml', 'collection'],
    'the quick menu' => ['quick-menu.yml', 'quick-menu'],
    'a file of a module alone' => ['sales/bank-imports/bank.yml', null],
]);

it('writes the schema of every kind for an editor, with the registered picklists', function (): void {
    app(PicklistRegistryService::class)->register('zzColors', fn(): array => []);

    $this->artisan('noerd:schema', ['--path' => $this->folder])->assertSuccessful();

    $schema = File::json("{$this->folder}/detail.json");
    $sources = array_column(array_column($schema['$defs']['field']['properties']['options']['anyOf'], 'properties'), 'picklist');

    expect($schema['$ref'])->toBe('#/$defs/detail')
        ->and($sources[0]['examples'])->toContain('zzColors')
        ->and($schema['$defs']['field']['properties']['type']['examples'])->toContain('select')
        ->and(File::glob("{$this->folder}/*.json"))->toHaveCount(count($this->yamlSchemaService->kinds()));
});

it('writes them into the configured app-configs folder by default', function (): void {
    $this->artisan('noerd:schema')->assertSuccessful();

    expect(appConfigsPath('.schema/detail.json'))->toBeFile();

    File::deleteDirectory(appConfigsPath('.schema'));
});

it('says nothing in the schema that the check does not read', function (): void {
    $read = ['$ref', 'anyOf', 'enum', 'type', 'items', 'properties', 'minimum', 'maximum', 'required', 'additionalProperties', 'description'];
    $unread = [];
    $walk = function (array $schema, string $at) use (&$walk, &$unread, $read): void {
        foreach (array_diff(array_keys($schema), $read) as $keyword) {
            $unread[] = "{$at}.{$keyword}";
        }

        foreach ([...$schema['properties'] ?? [], ...$schema['anyOf'] ?? []] as $name => $child) {
            $walk($child, "{$at}.{$name}");
        }

        if (isset($schema['items'])) {
            $walk($schema['items'], "{$at}[]");
        }
    };

    foreach ($this->yamlSchemaService->schema('detail')['$defs'] as $name => $definition) {
        $walk($definition, $name);
    }

    expect($unread)->toBe([]);
});

it('checks the texts of a save button by the state of the form', function (mixed $saveLabel, array $locations): void {
    expect(array_column($this->yamlSchemaService->validate('detail', ['saveLabel' => $saveLabel]), 'location'))->toBe($locations);
})->with([
    'one text' => ['Publish', []],
    'variants' => [[['label' => 'Publish', 'showIf' => ['field' => 'state', 'value' => 'draft']], ['label' => 'Save']], []],
    'a typo in a variant' => [[['label' => 'Publish', 'showWhen' => 'draft']], ['saveLabel[0].showWhen']],
    'a number' => [5, ['saveLabel']],
]);
