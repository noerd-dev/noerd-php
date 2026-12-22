<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Noerd\Models\NoerdTenant;
use Noerd\Tests\Support\ScreenOnly\ZzScreenItem;
use Noerd\Tests\Support\UsesScreenItems;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, UsesScreenItems::class);

/**
 * @param  array<string, mixed>|null  $summary
 */
function zzSummaryList(?array $summary): void
{
    test()->writeItemScreens([
        'columns' => [
            ['field' => 'title', 'label' => 'Title'],
            ['field' => 'status', 'label' => 'Status'],
            ['field' => 'amount', 'label' => 'Amount', 'type' => 'number'],
        ],
        'searchableColumns' => ['title'],
        ...($summary === null ? [] : ['summary' => $summary]),
    ]);
}

/**
 * @return list<string|null>|null
 */
function zzSummaryOf(string $url): ?array
{
    $summary = test()->get($url)->assertOk()->inertiaProps('list.summary');

    return $summary === null ? null : array_column($summary, 'text');
}

beforeEach(function (): void {
    actingAsNoerdUserForApp('ZZSCREEN');
    zzSummaryList(['label' => 'Zz total', 'sum' => ['amount']]);
    $this->routeItems();

    foreach (['Pen' => 10, 'Ink' => 20, 'Cup' => 30] as $title => $amount) {
        ZzScreenItem::create(['title' => $title, 'amount' => $amount]);
    }
});

it('adds up every record of the list, whatever the page shows', function (): void {
    expect($this->get('/zz-items?per_page=1')->assertOk()->inertiaProps('list.summary'))->toBe([
        ['text' => 'Zz total', 'alignRight' => false],
        ['text' => null, 'alignRight' => false],
        ['text' => '60', 'alignRight' => true],
    ]);
});

it('adds up only what the search selects', function (): void {
    expect(zzSummaryOf('/zz-items?search=Ink'))->toBe(['Zz total', null, '20']);
});

it('never adds up the records of another tenant', function (): void {
    inTenant(NoerdTenant::factory()->create(), fn() => ZzScreenItem::create(['title' => 'Foreign', 'amount' => 500]));

    expect(zzSummaryOf('/zz-items'))->toBe(['Zz total', null, '60']);
});

it('shows the figures of a lookup for the listed records, the label below the first column without one', function (): void {
    zzSummaryList(['label' => 'Zz total', 'lookup' => 'zz_item_status_totals']);

    expect(zzSummaryOf('/zz-items'))->toBe(['3', 'Zz total', null])
        ->and(zzSummaryOf('/zz-items?search=Ink'))->toBe(['1', 'Zz total', null]);
});

it('sends no summary row while the YAML names none or its lookup is unknown', function (?array $summary): void {
    zzSummaryList($summary);

    expect(zzSummaryOf('/zz-items'))->toBeNull();
})->with([
    'none' => [null],
    'an unknown lookup' => [['lookup' => 'zz_unknown']],
]);
