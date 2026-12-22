<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Validator;
use Noerd\Layout\FieldRules;
use Noerd\Services\PicklistRegistryService;
use Noerd\Tests\TestCase;

uses(TestCase::class);

function zzFieldAccepts(array $field, mixed $value, array $columns = [], mixed $stored = null): bool
{
    return Validator::make(['value' => $value], ['value' => FieldRules::for(['field' => 'value', ...$field], $columns, $stored)])->passes();
}

it('accepts and refuses a value by the rule keys of the field', function (array $field, mixed $accepted, mixed $refused): void {
    expect(zzFieldAccepts($field, $accepted))->toBeTrue()
        ->and(zzFieldAccepts($field, $refused))->toBeFalse();
})->with([
    'required' => [['required' => true], 'a', ''],
    'min of a text' => [['min' => 3], 'abc', 'ab'],
    'max of a text' => [['max' => 3], 'abc', 'abcd'],
    'min of a number' => [['type' => 'number', 'min' => 3], 3, 2],
    'max of a number' => [['type' => 'number', 'max' => 3], 3, 4],
    'max of an amount' => [['type' => 'currency', 'max' => 9.5], '9.5', '9.51'],
    'pattern' => [['pattern' => '^[A-Z]/\d$'], 'A/1', 'A1'],
    'pattern with a slash it escapes itself' => [['pattern' => '^a\/b$'], 'a/b', 'a\/b'],
    'pattern with umlauts' => [['pattern' => '^\p{Lu}+$'], 'ÄÖ', 'äö'],
    'format email' => [['format' => 'email'], 'a@example.com', 'a'],
    'format url' => [['format' => 'url'], 'https://example.com', 'example'],
    'format uuid' => [['format' => 'uuid'], '9b2f6c1e-7d7a-4c39-9b1e-2f0f6f0a1c11', '9b2f'],
    'format integer' => [['format' => 'integer'], '12', '1.2'],
    'format time' => [['format' => 'time'], '08:30', '8h30'],
    'format time with seconds' => [['format' => 'time'], '08:30:15', '25:00'],
    'type email' => [['type' => 'email'], 'a@example.com', 'a'],
    'type number' => [['type' => 'number'], '1.5', 'a'],
    'type date' => [['type' => 'date'], '2026-01-31', 'soon'],
    'type datetime' => [['type' => 'datetime'], '2026-01-31 08:00', 'soon'],
    'type checkbox' => [['type' => 'checkbox'], true, 'yes'],
    'options' => [['type' => 'select', 'options' => [['value' => 'a', 'label' => 'A']]], 'a', 'b'],
]);

it('leaves an empty value alone unless the field is required', function (): void {
    expect(zzFieldAccepts(['min' => 3, 'format' => 'email', 'pattern' => '^a$'], null))->toBeTrue();
});

it('asks of a read-only value only that a required one is there', function (): void {
    expect(FieldRules::for(['field' => 'value', 'readOnly' => true, 'max' => 1]))->toBe([])
        ->and(zzFieldAccepts(['readOnly' => true, 'required' => true, 'max' => 1], 'long'))->toBeTrue()
        ->and(zzFieldAccepts(['readOnly' => true, 'required' => true], null))->toBeFalse();
});

it('takes the stored value of a select, and any where other values are allowed', function (): void {
    $select = ['type' => 'select', 'options' => [['value' => 'a', 'label' => 'A']]];

    expect(zzFieldAccepts($select, 'old', stored: 'old'))->toBeTrue()
        ->and(zzFieldAccepts($select, 'new', stored: 'old'))->toBeFalse()
        ->and(zzFieldAccepts([...$select, 'allowOther' => true], 'new'))->toBeTrue();
});

it('checks a choice against what its picklist offers and the stored value', function (string $type): void {
    $offered = ['a' => 'A', 1 => 'One'];
    app(PicklistRegistryService::class)->register('zzOwn', function () use (&$offered): array {
        return $offered;
    });
    $field = ['type' => $type, 'options' => ['picklist' => 'zzOwn']];

    expect(zzFieldAccepts($field, 'a'))->toBeTrue()
        ->and(zzFieldAccepts($field, 1))->toBeTrue()
        ->and(zzFieldAccepts($field, '1'))->toBeTrue()
        ->and(zzFieldAccepts($field, null))->toBeTrue()
        ->and(zzFieldAccepts($field, 'new'))->toBeFalse()
        ->and(zzFieldAccepts($field, ['a']))->toBeFalse()
        ->and(zzFieldAccepts($field, 'old', stored: 'old'))->toBeTrue()
        ->and(zzFieldAccepts([...$field, 'allowOther' => true], 'new'))->toBeTrue()
        ->and(zzFieldAccepts(['type' => $type, 'options' => ['picklist' => 'zzUnregistered']], 'new'))->toBeTrue();

    $offered = [];

    expect(zzFieldAccepts($field, 'a'))->toBeFalse();
})->with(['select', 'picklist']);

it('checks every value of several choices', function (array $options): void {
    app(PicklistRegistryService::class)->register('zzOwn', fn(): array => ['a' => 'A', 1 => 'One']);
    $field = ['type' => 'belongsToMany', 'options' => $options];

    expect(zzFieldAccepts($field, ['a', 1]))->toBeTrue()
        ->and(zzFieldAccepts($field, []))->toBeTrue()
        ->and(zzFieldAccepts($field, ['a', 'new']))->toBeFalse()
        ->and(zzFieldAccepts($field, [['a']]))->toBeFalse()
        ->and(zzFieldAccepts($field, ['a', 'old'], stored: ['old']))->toBeTrue();
})->with([
    'a picklist' => [['picklist' => 'zzOwn']],
    'rows' => [[['value' => 'a', 'label' => 'A'], ['value' => 1, 'label' => 'One']]],
]);

it('names the field in the message as its label does', function (): void {
    app(PicklistRegistryService::class)->register('zzOwn', fn(): array => []);
    $rules = ['value' => FieldRules::for(['field' => 'value', 'type' => 'select', 'options' => ['picklist' => 'zzOwn']])];

    expect(Validator::make(['value' => 'x'], $rules, attributes: ['value' => 'Zz Label'])->errors()->first('value'))
        ->toBe(__('validation.in', ['attribute' => 'Zz Label']));
});

it('keeps a text within its column, also where the field allows more', function (): void {
    $columns = ['value' => ['type_name' => 'varchar', 'type' => 'varchar(5)']];

    expect(zzFieldAccepts([], '12345', $columns))->toBeTrue()
        ->and(zzFieldAccepts([], '123456', $columns))->toBeFalse()
        ->and(zzFieldAccepts(['max' => 10], '123456', $columns))->toBeFalse()
        ->and(zzFieldAccepts(['max' => 3], '1234', $columns))->toBeFalse()
        ->and(zzFieldAccepts([], '123456', ['value' => ['type_name' => 'text', 'type' => 'text']]))->toBeTrue()
        ->and(zzFieldAccepts(['field' => 'custom_attributes.value'], '123456', $columns))->toBeTrue();
});
