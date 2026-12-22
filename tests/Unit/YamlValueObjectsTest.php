<?php

declare(strict_types=1);

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Validator;
use Noerd\Dashboard\DashboardCard;
use Noerd\Data\CountSource;
use Noerd\Data\ListGroup;
use Noerd\Data\SetupCollectionDefinitionData;
use Noerd\Helpers\MediaFileField;
use Noerd\Resources\Field;
use Noerd\Tests\TestCase;

uses(TestCase::class);

it('reads the definition of a setup collection and keeps the further keys of a field', function (): void {
    $definition = SetupCollectionDefinitionData::fromArray([
        'key' => 'ZZ_KINDS', 'title' => 'Kind', 'listTitle' => 'Kinds', 'description' => 'What there is',
        'fields' => [['field' => 'name', 'label' => 'Name', 'type' => 'translatableText', 'span' => 8, 'required' => true], ['field' => 'code']],
    ], 'zz_kinds');

    expect($definition->toArray())->toBe([
        'filename' => 'zz_kinds', 'key' => 'ZZ_KINDS', 'title' => 'Kind', 'listTitle' => 'Kinds', 'description' => 'What there is',
        'fields' => [
            ['field' => 'name', 'label' => 'Name', 'type' => 'translatableText', 'span' => 8, 'required' => true],
            ['field' => 'code', 'label' => '', 'type' => 'text', 'span' => 6],
        ],
    ]);
});

it('names a collection after its file where the YAML does not', function (): void {
    expect(SetupCollectionDefinitionData::fromArray([], 'zz_kinds'))->key->toBe('ZZ_KINDS')->listTitle->toBe('zz_kinds')->fields->toBe([]);
});

it('reads a dashboard card', function (): void {
    $card = DashboardCard::fromYaml(['title' => 'Open', 'icon' => 'cpu', 'accent' => true, 'url' => 'https://example.test', 'in' => 'tab'])->toArray();

    expect($card)->toMatchArray(['title' => 'Open', 'icon' => 'cpu', 'accent' => true])
        ->and($card['link'])->toBe(['url' => 'https://example.test', 'modal' => false, 'newTab' => true])
        ->and(DashboardCard::fromYaml(['title' => 'Plain'])->toArray())->toMatchArray(['icon' => null, 'accent' => false, 'link' => null]);
});

it('reads a figure', function (): void {
    expect(CountSource::of(['resource' => 'zz_item', 'filters' => ['status' => 'open']]))->resource->toBe('zz_item')->filters->toBe(['status' => 'open'])
        ->and(CountSource::of(['lookup' => 'zz_count', 'arguments' => ['id' => 1]]))->lookup->toBe('zz_count')->arguments->toBe(['id' => 1]);
});

it('reads the groups of a list', function (): void {
    expect(ListGroup::of(['groupBy' => ['field' => 'status', 'direction' => 'desc', 'heading' => 'status_label', 'sum' => ['amount', 'a b']]]))
        ->field->toBe('status')->direction->toBe('desc')->heading->toBe('status_label')->sum->toBe(['amount'])
        ->and(ListGroup::of(['groupBy' => 'status']))->direction->toBe('asc')->heading->toBeNull()
        ->and(ListGroup::of(['groupBy' => 'status; drop']))->toBeNull();
});

it('reads the extensions a media field takes', function (): void {
    expect(MediaFileField::extensions(['extensions' => ['.PDF', 'mp4 ', 'pdf', '../x', 7]]))->toBe(['pdf', 'mp4'])
        ->and(MediaFileField::extensions([]))->toBe([]);
});

it('refuses a media file sent as anything but an id with a validation error', function (mixed $value): void {
    $validator = Validator::make(['logo' => $value], ['logo' => MediaFileField::rules(['field' => 'logo'], 5)]);

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->first('logo'))->toBe(__('The chosen file does not exist.'));
})->with([
    'a list' => [[5]],
    'a map' => [['id' => 5]],
    'a word' => ['logo.png'],
]);

it('takes the stored media file without asking the library', function (): void {
    $validator = Validator::make(['logo' => '5'], ['logo' => MediaFileField::rules(['field' => 'logo'], 5)]);

    expect($validator->passes())->toBeTrue();
});

it('tells a client the shape and the extensions of a file', function (): void {
    $schema = new JsonSchemaTypeFactory();
    $one = Field::file('scan', accept: ['pdf', 'png'])->schema($schema, true)->toArray();
    $many = Field::file('scans', multiple: true)->schema($schema, true)->toArray();

    expect($one['type'])->toBe('object')
        ->and($one['description'])->toContain('Extensions: pdf, png.')
        ->and($many['type'])->toBe('array')
        ->and($many['items']['properties'])->toHaveKeys(['name', 'content_base64']);
});

it('names what is wrong with a count', function (mixed $config, ?string $problem): void {
    expect(CountSource::problem($config))->toBe($problem)
        ->and(CountSource::of($config) === null)->toBe($problem !== null);
})->with([
    'a lookup' => [['lookup' => 'zz', 'arguments' => ['a' => 1]], null],
    'a resource' => [['resource' => 'zz', 'filters' => ['a' => 1]], null],
    'no map' => ['zz', '`count:` names a `lookup:` (with `arguments:`) or a `resource:` (with `filters:`).'],
    'nothing named' => [['filters' => []], '`count:` names a `lookup:` (with `arguments:`) or a `resource:` (with `filters:`).'],
    'both' => [['lookup' => 'zz', 'resource' => 'zz'], '`count:` names a `lookup:` or a `resource:`, never both.'],
    'filters that are no map' => [['resource' => 'zz', 'filters' => 'a'], '`count.filters` is a map of names to values.'],
    'a lookup with filters' => [['lookup' => 'zz', 'filters' => []], 'A lookup takes `arguments:`, a resource `filters:`.'],
    'a resource with arguments' => [['resource' => 'zz', 'arguments' => []], 'A resource takes `filters:`, a lookup `arguments:`.'],
]);
