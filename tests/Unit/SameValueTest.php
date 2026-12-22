<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Noerd\Enums\ScreenKind;
use Noerd\Helpers\SameValue;

it('compares what a client sent with the stored value, whatever type it travelled as', function (mixed $sent, mixed $held, bool $same): void {
    expect(SameValue::of($sent, $held))->toBe($same);
})->with([
    'a number as text' => ['12', 12, true],
    'an emptied value' => ['', null, true],
    'a checkbox' => ['1', true, true],
    'an enum by its value' => ['list', ScreenKind::List, true],
    'a date in another notation' => ['2026-01-02T00:00:00+00:00', Carbon::parse('2026-01-02'), true],
    'no date' => ['soon', Carbon::parse('2026-01-02'), false],
    'a list' => [[1, 2], [1, 2], true],
    'another value' => ['13', 12, false],
]);
