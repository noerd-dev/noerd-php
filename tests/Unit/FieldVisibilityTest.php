<?php

declare(strict_types=1);

use Noerd\Layout\FieldVisibility;
use Noerd\Tests\TestCase;

uses(TestCase::class);

it('hands the conditions to the frontend as data', function (array $entry, ?array $conditions): void {
    expect(FieldVisibility::conditions($entry))->toBe($conditions);
})->with([
    'a field that is filled' => [['showIf' => 'hasEmail'], [['path' => 'hasEmail', 'value' => null, 'negate' => false]]],
    'both conditions, a number as text' => [
        ['showIf' => ['field' => 'kind', 'value' => 'a'], 'showIfNot' => ['field' => 'rank', 'value' => 2.0]],
        [['path' => 'kind', 'value' => 'a', 'negate' => false], ['path' => 'rank', 'value' => '2', 'negate' => true]],
    ],
    'a boolean' => [['showIf' => ['field' => 'is_active', 'value' => true]], [['path' => 'is_active', 'value' => true, 'negate' => false]]],
    'a name that is no path' => [['showIf' => ['field' => 'x" onclick="evil()', 'value' => 'a']], [['path' => 'xonclickevil', 'value' => 'a', 'negate' => false]]],
    'no condition' => [['label' => 'Plain'], null],
]);

it('holds a condition without a value while the field is filled', function (mixed $actual, bool $holds): void {
    expect(FieldVisibility::visibleOn(['showIf' => 'owner.name'], ['owner' => ['name' => $actual]]))->toBe($holds)
        ->and(FieldVisibility::visibleOn(['showIfNot' => 'owner.name'], ['owner' => ['name' => $actual]]))->toBe(! $holds);
})->with([
    'a text' => ['Zz', true],
    'the text 0' => ['0', true],
    'an empty text' => ['', false],
    'zero' => [0, false],
    'null' => [null, false],
]);

it('hides a field that is never shown', function (): void {
    expect(FieldVisibility::visibleOn(['show' => false], []))->toBeFalse()
        ->and(FieldVisibility::visibleOn(['show' => true], []))->toBeTrue();
});

it('holds a boolean condition by whether the field is filled', function (mixed $actual, bool $filled): void {
    $visible = fn(bool $expected, string $key = 'showIf'): bool => FieldVisibility::visibleOn([$key => ['field' => 'field', 'value' => $expected]], ['field' => $actual]);

    expect($visible(true))->toBe($filled)
        ->and($visible(false))->toBe(! $filled)
        ->and($visible(true, 'showIfNot'))->toBe(! $filled);
})->with([
    'true' => [true, true],
    'one' => [1, true],
    'the text true' => ['true', true],
    'any other text' => ['yes', true],
    'a list' => [['a'], true],
    'false' => [false, false],
    'zero' => [0, false],
    'the text 0' => ['0', false],
    'the text false' => ['false', false],
    'an empty text' => ['', false],
    'null' => [null, false],
    'an empty list' => [[], false],
]);

it('holds any other condition by the field read as text', function (mixed $expected, mixed $actual, bool $holds): void {
    expect(FieldVisibility::visibleOn(['showIf' => ['field' => 'field', 'value' => $expected]], ['field' => $actual]))->toBe($holds);
})->with([
    'a number' => ['1', 1, true],
    'a number in the YAML' => [1, '1', true],
    'a whole float' => ['2', 2.0, true],
    'a decimal' => ['1.5', 1.5, true],
    'true' => ['true', true, true],
    'true is not 1' => ['1', true, false],
    'nothing' => ['', null, true],
    'another text' => ['company', 'person', false],
]);
