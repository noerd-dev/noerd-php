<?php

declare(strict_types=1);

use Noerd\Helpers\FormatHelper;
use Noerd\Layout\ColumnFilterParser;
use Noerd\Models\NoerdTenant;
use Noerd\Tests\TestCase;

uses(TestCase::class);

/**
 * The where clauses a filter adds to a query.
 *
 * @return list<array<string, mixed>>
 */
function zzFilterWheres(string $field, string $type, string $raw): array
{
    $query = NoerdTenant::query();
    ColumnFilterParser::apply($query, $field, $type, $raw);

    return $query->getQuery()->wheres;
}

it('splits an operator from its value', function (string $raw, ?string $operator, string $value): void {
    expect(ColumnFilterParser::parse($raw))->toBe(['op' => $operator, 'value' => $value]);
})->with([
    'greater than' => ['>0', '>', '0'],
    'greater or equal' => ['>=10', '>=', '10'],
    'less than' => ['<5', '<', '5'],
    'less or equal' => ['<= 10', '<=', '10'],
    'equals' => ['=rot', '=', 'rot'],
    'not equals' => ['!=rot', '!=', 'rot'],
    'not equals in angle brackets' => ['<>rot', '!=', 'rot'],
    'surrounding whitespace' => ['  >=  7 ', '>=', '7'],
    'no operator' => ['rot', null, 'rot'],
    'operator only' => ['>=', '>=', ''],
]);

it('reads a bare operator as a question for empty or filled values', function (string $raw, ?bool $empty): void {
    expect(ColumnFilterParser::emptiness($raw))->toBe($empty);
})->with([
    'bare equals' => ['=', true],
    'bare equals with whitespace' => [' = ', true],
    'bare not equals' => ['!=', false],
    'bare angle brackets' => ['<>', false],
    'equals with a value' => ['=x', null],
    'a bare comparison' => ['>', null],
]);

it('searches a plain text anywhere in the column and takes wildcards literally', function (): void {
    $query = NoerdTenant::query();
    ColumnFilterParser::apply($query, 'name', 'text', '50%_a!b');

    expect($query->getQuery()->wheres)->toHaveCount(1)
        ->and($query->getQuery()->wheres[0]['sql'])->toContain("like ? escape '!'")
        ->and($query->getBindings())->toBe(['%50!%!_a!!b%']);
});

it('ignores the case of a value inside JSON on MySQL and MariaDB', function (string $driver): void {
    config()->set('database.connections.zz_json', ['driver' => $driver, 'host' => 'zz.invalid', 'database' => 'zz', 'prefix' => '']);
    $sql = function (string $field): string {
        $query = NoerdTenant::on('zz_json');
        ColumnFilterParser::applyLikeContains($query, $field, 'steff');

        return $query->getQuery()->wheres[0]['sql'];
    };

    expect($sql('custom_attributes->nickname'))->toContain("using utf8mb4) collate utf8mb4_unicode_ci like ? escape '!'")
        ->and($sql('name'))->not->toContain('collate');
})->with(['mysql', 'mariadb']);

it('compares a column with the value of the filter', function (string $field, string $type, string $raw, string $operator, mixed $value): void {
    $wheres = zzFilterWheres($field, $type, $raw);

    expect($wheres)->toHaveCount(1)
        ->and($wheres[0])->toMatchArray(['operator' => $operator, 'value' => $value]);
})->with([
    'an exact text' => ['name', 'text', '=rot', '=', 'rot'],
    'a later text' => ['name', 'text', '>m', '>', 'm'],
    'a greater number' => ['amount', 'number', '>0', '>', 0],
    'a plain number' => ['amount', 'number', '5', '=', 5],
    'a decimal with a comma' => ['amount', 'number', '>=2,5', '>=', 2.5],
    'yes' => ['is_active', 'bool', '1', '=', true],
    'no' => ['is_active', 'boolCheck', '0', '=', false],
    'true' => ['is_active', 'bool', 'true', '=', true],
    'equals false' => ['is_active', 'bool', '=False', '=', false],
    'a badge' => ['status', 'badge', 'draft', '=', 'draft'],
    'a select' => ['status', 'select', 'draft', '=', 'draft'],
    'exactly a badge' => ['status', 'badge', '=draft', '=', 'draft'],
]);

it('counts an empty value as different from the one it excludes', function (string $type, string $raw, mixed $value): void {
    $wheres = zzFilterWheres('zz', $type, $raw);

    expect($wheres)->toHaveCount(1)
        ->and($wheres[0]['type'])->toBe('Nested')
        ->and($wheres[0]['query']->wheres[0])->toMatchArray(['operator' => '!=', 'value' => $value])
        ->and($wheres[0]['query']->wheres[1])->toMatchArray(['type' => 'Null', 'boolean' => 'or']);
})->with([
    'a text' => ['text', '!=rot', 'rot'],
    'a number' => ['number', '<>5', 5],
    'a date' => ['date', '!=2026-01-01', '2026-01-01'],
    'a badge' => ['badge', '!=paid', 'paid'],
    'a select' => ['select', '<>paid', 'paid'],
    'yes' => ['bool', '!=1', true],
]);

it('narrows a date and a datetime column by the day', function (string $type, string $raw, string $operator, string $day): void {
    $wheres = zzFilterWheres('created_at', $type, $raw);

    expect($wheres)->toHaveCount(1)
        ->and($wheres[0])->toMatchArray(['type' => 'Date', 'operator' => $operator, 'value' => $day]);
})->with([
    'an ISO date' => ['date', '2026-01-01', '=', '2026-01-01'],
    'an ISO date with an operator' => ['date', '>=2026-01-01', '>=', '2026-01-01'],
    'a German date' => ['date', '<=17.07.2026', '<=', '2026-07-17'],
    'a datetime column' => ['datetime', '2026-01-15', '=', '2026-01-15'],
]);

it('asks for empty values by the type of the column', function (string $field, string $type, array $expected): void {
    $empty = zzFilterWheres($field, $type, '=');
    $empty = $empty[0]['type'] === 'Nested' ? $empty[0]['query']->wheres : $empty;

    expect(array_column($empty, 'type'))->toBe($expected)
        ->and(array_column(zzFilterWheres($field, $type, '!='), 'type'))->toBe(['NotNull', ...array_slice($expected, 1)]);
})->with([
    'text' => ['name', 'text', ['Null', 'Basic']],
    'number' => ['amount', 'number', ['Null']],
    'date' => ['created_at', 'date', ['Null']],
    'a number inside JSON' => ['custom_attributes->amount', 'number', ['Null', 'Basic']],
]);

it('ignores an input without a value', function (string $type, string $raw): void {
    expect(zzFilterWheres('name', $type, $raw))->toBeEmpty()
        ->and(ColumnFilterParser::unreadable($type, $raw))->toBeFalse();
})->with([
    'nothing' => ['text', ''],
    'whitespace' => ['text', '   '],
]);

it('ignores and reports a value it cannot read', function (string $type, string $raw): void {
    expect(zzFilterWheres('name', $type, $raw))->toBeEmpty()
        ->and(ColumnFilterParser::unreadable($type, $raw))->toBeTrue();
})->with([
    'a bare comparison of a text' => ['text', '>='],
    'a bare comparison of a date' => ['date', '>='],
    'neither yes nor no' => ['bool', 'maybe'],
    'more than yes' => ['bool', '>1'],
    'a word in a number column' => ['number', '>abc'],
    'an infinite number' => ['number', '>1e999'],
    'words in a date column' => ['date', '> someday soonish'],
    'a bare number in a date column' => ['date', '2026'],
    'a day the month does not have' => ['date', '31.02.2026'],
]);

it('reads a date in the notation of the reader', function (string $locale, string $raw, string $day): void {
    app()->setLocale($locale);
    FormatHelper::clearCache();

    expect(array_column(zzFilterWheres('created_at', 'date', $raw), 'value'))->toBe([$day]);
})->with([
    'day first' => ['fr', '03/04/2026', '2026-04-03'],
    'month first' => ['en', '03/04/2026', '2026-03-04'],
    'two-digit year' => ['de', '>=3.4.26', '2026-04-03'],
]);

it('reads a number in the notation of the reader', function (string $locale, string $raw, int|float $number): void {
    app()->setLocale($locale);
    FormatHelper::clearCache();

    expect(array_column(zzFilterWheres('amount', 'currency', $raw), 'value'))->toBe([$number]);
})->with([
    'German thousands' => ['de', '>1.000', 1000],
    'German thousands and decimals' => ['de', '-1.234.567,5', -1234567.5],
    'a plain decimal in German' => ['de', '1.5', 1.5],
    'a fraction with three digits' => ['de', '0.125', 0.125],
    'English thousands' => ['en', '1,000.50', 1000.5],
    'French thousands' => ['fr', "1\u{202F}000,5", 1000.5],
    'French thousands typed with a space' => ['fr', '1 000', 1000],
]);
