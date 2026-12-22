<?php

declare(strict_types=1);

use Noerd\Helpers\LayoutFields;
use Noerd\Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    $this->fields = [
        ['field' => 'a'],
        ['type' => 'block', 'fields' => [['field' => 'b'], ['field' => 'c']]],
        ['type' => 'block', 'fields' => [['field' => 'd']]],
        ['type' => 'block', 'title' => 'Text only'],
        'no field',
    ];
});

it('visits the fields inside blocks and stops where the visitor says so', function (): void {
    $seen = [];
    $finished = LayoutFields::walk($this->fields, function (array $field) use (&$seen): ?bool {
        $seen[] = $field['field'];

        return $field['field'] === 'c' ? false : null;
    });

    expect($finished)->toBeFalse()
        ->and($seen)->toBe(['a', 'b', 'c'])
        ->and(LayoutFields::walk($this->fields, fn(array $field): null => null))->toBeTrue();
});

it('rewrites the fields inside blocks in their place', function (): void {
    $mapped = LayoutFields::map($this->fields, fn(array $field): array => [...$field, 'span' => 6]);

    expect($mapped[0])->toBe(['field' => 'a', 'span' => 6])
        ->and($mapped[1]['fields'][1])->toBe(['field' => 'c', 'span' => 6])
        ->and($mapped[1])->not->toHaveKey('span')
        ->and($mapped[4])->toBe('no field');
});

it('drops a block with its last field, never one that held none', function (): void {
    $kept = LayoutFields::filter($this->fields, fn(array $field): bool => in_array($field['field'], ['a', 'b'], true));

    expect($kept)->toBe([
        ['field' => 'a'],
        ['type' => 'block', 'fields' => [['field' => 'b']]],
        ['type' => 'block', 'title' => 'Text only', 'fields' => []],
        'no field',
    ]);
});

it('keeps the names column paths use and drops every other one, also inside blocks', function (): void {
    $dropped = [];

    $fields = LayoutFields::withoutUnsafeNames([
        ['field' => 'Edge A top'],
        ['field' => 'Tray N/S'],
        ['field' => 'Länge'],
        ['field' => 'custom_attributes.sap_number'],
        ['field' => 'foo();alert(document.cookie)//'],
        ['field' => "x' + alert(1) + '"],
        ['field' => ['a']],
        ['type' => 'spacer'],
        ['type' => 'block', 'fields' => [['field' => 'email'], ['field' => 'a`b']]],
    ], function (string $name) use (&$dropped): void {
        $dropped[] = $name;
    });

    expect($fields)->toBe([
        ['field' => 'Edge A top'],
        ['field' => 'Tray N/S'],
        ['field' => 'Länge'],
        ['field' => 'custom_attributes.sap_number'],
        ['type' => 'spacer'],
        ['type' => 'block', 'fields' => [['field' => 'email']]],
    ])
        ->and($dropped)->toBe(['foo();alert(document.cookie)//', "x' + alert(1) + '", 'array', 'a`b']);
});
