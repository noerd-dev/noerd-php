<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Noerd\Layout\ColumnFilterParser;
use Noerd\Layout\ListFilter;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

describe('a filter of days and years', function (): void {
    beforeEach(function (): void {
        foreach (['2024-12-31 23:59:00', '2025-01-01 00:00:00', '2025-06-15 12:00:00', '2025-12-31 23:59:00', '2026-01-01 00:00:00'] as $createdAt) {
            NoerdTenant::factory()->create(['name' => $createdAt])->forceFill(['created_at' => $createdAt])->saveQuietly();
        }
    });

    it('narrows to the whole days and years it names, and to nothing for a value it cannot read', function (string $kind, string $value, array $expected): void {
        $query = NoerdTenant::query()->orderBy('id');
        ListFilter::constrain($query, 'created_at', $kind, $value);

        expect($query->pluck('name')->map(fn(string $name): string => mb_substr($name, 0, 10))->all())->toBe($expected);
    })->with([
        'a year' => [ListFilter::KIND_YEARS, '2025', ['2025-01-01', '2025-06-15', '2025-12-31']],
        'from a day' => [ListFilter::KIND_DATE_FROM, '2025-12-31', ['2025-12-31', '2026-01-01']],
        'until a day, that day included' => [ListFilter::KIND_DATE_UNTIL, '2025-06-15', ['2024-12-31', '2025-01-01', '2025-06-15']],
        'half a year number' => [ListFilter::KIND_YEARS, '25', []],
        'SQL in the year' => [ListFilter::KIND_YEARS, '2025 or 1=1', []],
        'a word as day' => [ListFilter::KIND_DATE_FROM, 'soon', []],
        'an empty day' => [ListFilter::KIND_DATE_UNTIL, '', []],
    ]);

    it('offers the years the column holds, the newest first', function (): void {
        $filter = ListFilter::fromArray(['label' => 'Year', 'field' => 'created_at', 'type' => 'years'], NoerdTenant::class);

        expect(array_map('strval', array_keys($filter->toArray()['options'])))->toBe(['2026', '2025', '2024']);
    });
});

it('narrows by a column of a related record, a missing one counting as empty', function (string $raw, array $expected): void {
    $named = NoerdUser::factory()->create(['name' => 'Named']);
    $named->tenants()->attach(NoerdTenant::factory()->create(['name' => 'Zz North']));
    $blank = NoerdUser::factory()->create(['name' => 'Blank']);
    $blank->tenants()->attach(NoerdTenant::factory()->create(['name' => '']));
    NoerdUser::factory()->create(['name' => 'Alone']);

    $query = NoerdUser::query()->orderBy('id');
    ColumnFilterParser::applyRelation($query, 'tenants', 'name', 'text', $raw);

    expect($query->pluck('name')->all())->toBe($expected);
})->with([
    'a text' => ['north', ['Named']],
    'empty' => ['=', ['Blank', 'Alone']],
    'set' => ['!=', ['Named']],
    'another text' => ['!=Zz North', ['Blank', 'Alone']],
    'a comparison without a value' => ['>=', ['Named', 'Blank', 'Alone']],
]);
