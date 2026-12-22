<?php

declare(strict_types=1);

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Validator;
use Noerd\Resources\Field;
use Noerd\Services\PicklistRegistryService;
use Noerd\Tests\TestCase;

uses(TestCase::class);

it('refuses a spec it cannot read, naming the field and the reason', function (array $spec, string $message): void {
    expect(fn() => Field::fromArray('zz', $spec))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'no values' => [['type' => 'enum'], 'values is a list'],
    'values that are no plain values' => [['type' => 'enum', 'values' => [['a']]], 'values holds plain values only'],
    'a reference to nothing' => [['type' => 'reference', 'resource' => ''], 'a reference names its resource'],
    'a list without fields' => [['type' => 'list', 'fields' => ['name']], 'fields is a map of the child fields by name'],
    'a child that is no map' => [['type' => 'list', 'fields' => ['name' => 'string']], 'Field [zz.name]: a field is a map'],
    'no picklist' => [['type' => 'string', 'options' => ''], 'options names a picklist'],
    'no number' => [['type' => 'string', 'max' => 'ten'], 'max is a number'],
    'half a range' => [['type' => 'number', 'between' => [1]], 'between is a list of two numbers'],
    'an unknown format' => [['type' => 'string', 'format' => 'iban'], 'format is email, url or uuid'],
    'no pattern' => [['type' => 'string', 'pattern' => ''], 'pattern is a regular expression'],
]);

it('turns the neutral rules into validation rules in the written order', function (): void {
    $field = Field::fromArray('email', [
        'type' => 'string',
        'required' => true,
        'format' => 'email',
        'max' => 255,
        'rules' => ['ends_with:.test'],
    ]);

    expect($field->validationRules(true))->toBe(['email' => ['required', 'string', 'email', 'max:255', 'ends_with:.test']]);
});

it('describes what its spec declares', function (array $spec, array $described): void {
    expect(Field::fromArray('zz', $spec)->describe())->toBe(['name' => 'zz', ...$described]);
})->with([
    'an enum' => [['type' => 'enum', 'values' => ['open', 'paid'], 'nullable' => true], ['type' => 'enum', 'nullable' => true, 'values' => ['open', 'paid']]],
    'a reference' => [['type' => 'reference', 'resource' => 'zz_other', 'required' => true], ['type' => 'reference', 'required' => true, 'reference' => 'zz_other']],
    'a list' => [['type' => 'list', 'fields' => ['amount' => ['type' => 'number', 'min' => 0]]], ['type' => 'list', 'fields' => [['name' => 'amount', 'type' => 'number']]]],
    'its flags' => [['type' => 'datetime', 'readOnly' => true, 'sortable' => true, 'description' => 'When.'], ['type' => 'datetime', 'read_only' => true, 'sortable' => true, 'description' => 'When.']],
]);

it('tells a client the type of every field', function (Field $field, array $expected): void {
    expect($field->schema(new JsonSchemaTypeFactory(), true)->toArray())->toMatchArray($expected);
})->with([
    'string' => [fn() => Field::string('zz'), ['type' => 'string']],
    'integer' => [fn() => Field::integer('zz'), ['type' => 'integer']],
    'number' => [fn() => Field::number('zz'), ['type' => 'number']],
    'boolean' => [fn() => Field::boolean('zz'), ['type' => 'boolean']],
    'date' => [fn() => Field::date('zz')->description('Due.'), ['type' => 'string', 'format' => 'date', 'description' => 'Due. Format YYYY-MM-DD.']],
    'datetime' => [fn() => Field::datetime('zz'), ['type' => 'string', 'format' => 'date-time']],
    'reference' => [fn() => Field::reference('zz', 'zz_thing'), ['type' => 'integer', 'description' => 'The id of a zz_thing record.']],
    'enum' => [fn() => Field::enum('zz', ['a', 'b']), ['type' => 'string', 'enum' => ['a', 'b']]],
    'map' => [fn() => Field::map('zz'), ['type' => 'object']],
    'nullable' => [fn() => Field::string('zz')->nullable(), ['type' => ['string', 'null']]],
]);

it('requires a field only while creating, and the fields of a row always', function (): void {
    $schema = new JsonSchemaTypeFactory();
    $field = Field::object('address', [Field::string('city')->required(), Field::list('phones', [Field::string('number')->required()])]);

    $creating = $field->schema($schema, true)->toArray();
    $updating = $field->schema($schema, false)->toArray();

    expect($creating['required'])->toBe(['city'])
        ->and($updating)->not->toHaveKey('required')
        ->and($updating['properties']['phones']['items']['required'])->toBe(['number']);
});

it('validates what it holds, each field by its path', function (array $data, bool $creating, array $failing): void {
    $fields = [
        Field::string('name')->required(),
        Field::object('address', [Field::string('city')->required(), Field::list('phones', [Field::string('number')->required()])]),
        Field::list('tags', [Field::integer('id')]),
    ];
    $rules = array_merge(...array_map(fn(Field $field): array => $field->validationRules($creating), $fields));

    expect(array_keys(Validator::make($data, $rules)->errors()->toArray()))->toBe($failing);
})->with([
    'a complete record' => [['name' => 'A', 'address' => ['city' => 'B', 'phones' => [['number' => '1']]], 'tags' => [['id' => 1]]], true, []],
    'a new record without its fields' => [['address' => []], true, ['name', 'address.city']],
    'a change of one field' => [['tags' => [['id' => 1]]], false, []],
    'a changed row lacks its number' => [['address' => ['phones' => [['kind' => 'x']]]], false, ['address.phones.0.number']],
    'a wrong item' => [['tags' => [['id' => 'x']]], false, ['tags.0.id']],
]);

it('keeps everything but its name when renamed', function (): void {
    $field = Field::enum('zz', ['a'])->required()->nullable()->createOnly()->writeOnly()->sortable()->filterable()->description('Zz.')->rules(['in:a'])->optionsNamed('zzList');

    expect($field->renamed('other')->describe())->toBe([...$field->describe(), 'name' => 'other'])
        ->and($field->renamed('other')->validationRules(true)['other'])->toEqual($field->validationRules(true)['zz']);
});

it('names the resources it refers to, each by its path', function (): void {
    $field = Field::object('order', [Field::reference('customer_id', 'customer'), Field::list('rows', [Field::reference('article_id', 'article')])]);

    expect($field->references())->toBe(['order.customer_id' => 'customer', 'order.rows.*.article_id' => 'article']);
});

it('offers the options of its picklist, narrowed by a search', function (): void {
    app(PicklistRegistryService::class)->register('zzColours', fn(?string $search = null): array => array_filter(['r' => 'Red', 'g' => 'Green'], fn(string $label): bool => $search === null || str_contains($label, $search)));

    expect(Field::string('zz')->optionsNamed('zzColours')->optionsFor('Gre'))->toBe([['value' => 'g', 'label' => 'Green']])
        ->and(Field::string('zz')->optionsFor())->toBeNull()
        ->and(fn() => Field::string('zz')->optionsNamed('zzNobody')->optionsFor())->toThrow(InvalidArgumentException::class, 'No picklist [zzNobody]');
});
