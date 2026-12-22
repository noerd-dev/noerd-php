<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
use Noerd\Enums\Profile;
use Noerd\Helpers\ComputedValuePresenter;
use Noerd\Tests\TestCase;

uses(TestCase::class);

it('shows a computed value as its display type draws it', function (mixed $value, ?string $type, mixed $expected): void {
    expect(ComputedValuePresenter::present(value($value), $type))->toBe($expected);
})->with([
    'numeric text' => ['12.50', 'number', 12.5],
    'a yes as a number' => [true, 'currency', 1],
    'a number' => [0, 'number', 0],
    'text is no number' => ['many', 'number', null],
    'a date is no number' => [fn() => Carbon::parse('2026-01-02'), 'number', null],
    'yes as text' => ['Yes', 'bool', true],
    'another text is no yes' => ['perhaps', 'boolCheck', false],
    'zero is no' => [0.0, 'checkbox', false],
    'false stays false' => [false, 'boolean', false],
    'a date that exists is a yes' => [fn() => Carbon::parse('2026-01-02'), 'bool', true],
    'a date' => [fn() => Carbon::parse('2026-01-02 08:30:00'), 'date', '2026-01-02'],
    'a date written as text' => ['2026-01-02 08:30:00', 'datetime', '2026-01-02 08:30:00'],
    'text is no date' => ['tomorrow', 'date', null],
    'an impossible date' => ['2026-99-99', 'date', null],
    'a number is no date' => [2026, 'date', null],
    'a day without its time' => [fn() => Carbon::parse('2026-01-02'), null, '2026-01-02'],
    'a moment' => [fn() => Carbon::parse('2026-01-02 08:30:00'), 'text', '2026-01-02 08:30:00'],
    'yes and no as text' => [true, null, 'true'],
    'no as text' => [false, null, 'false'],
    'a float without trailing zeros' => [1.50, null, '1.5'],
    'an enum' => [Profile::Admin, null, Profile::Admin->value],
    'a stringable' => [fn() => new HtmlString('Zz'), null, 'Zz'],
    'nothing' => ['', 'number', null],
    'a list' => [[1, 2], null, null],
]);
