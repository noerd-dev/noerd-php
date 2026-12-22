<?php

declare(strict_types=1);

use Noerd\Layout\ListFilter;
use Noerd\Services\PicklistRegistryService;
use Noerd\Tests\TestCase;

uses(TestCase::class);

it('turns a date choice into the first day of its period', function (string $choice, string $day): void {
    $this->travelTo('2026-09-02');

    expect(ListFilter::resolveDate($choice))->toBe($day);
})->with([
    'today' => ['today', '2026-09-02'],
    'this week' => ['this_week', '2026-08-31'],
    'this month' => ['this_month', '2026-09-01'],
    'last month' => ['last_month', '2026-08-01'],
    'this quarter' => ['this_quarter', '2026-07-01'],
    'last quarter' => ['last_quarter', '2026-04-01'],
    'this year' => ['this_year', '2026-01-01'],
    'a picked date' => ['2026-03-31', '2026-03-31'],
]);

it('ends a period with its last day', function (string $choice, string $day): void {
    $this->travelTo('2026-09-02');

    expect(ListFilter::resolveDate($choice, ListFilter::KIND_DATE_UNTIL))->toBe($day);
})->with([
    'today' => ['today', '2026-09-02'],
    'this week' => ['this_week', '2026-09-06'],
    'this month' => ['this_month', '2026-09-30'],
    'last month' => ['last_month', '2026-08-31'],
    'this quarter' => ['this_quarter', '2026-09-30'],
    'last quarter' => ['last_quarter', '2026-06-30'],
    'this year' => ['this_year', '2026-12-31'],
    'a picked date' => ['2026-03-31', '2026-03-31'],
]);

it('counts back from the end of a month into the previous period', function (string $today, string $choice, string $day): void {
    $this->travelTo($today);

    expect(ListFilter::resolveDate($choice))->toBe($day);
})->with([
    'a month' => ['2026-03-31', 'last_month', '2026-02-01'],
    'a quarter' => ['2026-12-31', 'last_quarter', '2026-07-01'],
]);

it('reads no day off an empty or unknown date choice', function (string $choice): void {
    expect(ListFilter::resolveDate($choice))->toBeNull();
})->with(['empty' => '', 'whitespace' => '  ', 'unknown' => 'not a date']);

it('takes options as a map or as rows and drops the empty "all" entry', function (): void {
    $map = ListFilter::options('Status', 'status', ['' => 'All', 'open' => 'Open', 'done' => 'Done']);
    $entries = ListFilter::options('Status', 'status', [
        ['value' => 'open', 'label' => 'Open'],
        ['value' => 'done', 'label' => 'Done'],
    ]);

    expect($map->resolvedOptions())->toBe(['open' => 'Open', 'done' => 'Done'])
        ->and($entries->resolvedOptions())->toBe(['open' => 'Open', 'done' => 'Done'])
        ->and($map->toArray())->toBe([
            'label' => 'Status',
            'field' => 'status',
            'type' => 'picklist',
            'options' => ['open' => 'Open', 'done' => 'Done'],
        ]);
});

it('builds each type of filter, a picklist without one', function (array $filter, string $kind, array $choices): void {
    $listFilter = ListFilter::fromArray(['label' => 'Zz', 'field' => 'zz', ...$filter]);

    expect($listFilter->kind)->toBe($kind)
        ->and($listFilter->toArray()['type'])->toBe($kind)
        ->and(array_keys($listFilter->resolvedOptions()))->toBe($choices);
})->with([
    'no type' => [['options' => ['red' => 'Red']], ListFilter::KIND_PICKLIST, ['red']],
    'dateFrom' => [['type' => 'dateFrom'], ListFilter::KIND_DATE_FROM, ListFilter::DATE_PRESETS],
    'dateUntil' => [['type' => 'dateUntil'], ListFilter::KIND_DATE_UNTIL, ListFilter::DATE_PRESETS],
    'years without a model' => [['type' => 'years'], ListFilter::KIND_YEARS, []],
]);

it('refuses an unknown filter type', function (): void {
    ListFilter::fromArray(['label' => 'From', 'field' => 'show_from', 'type' => 'zz-unknown']);
})->throws(InvalidArgumentException::class, 'Unknown list filter type [zz-unknown] on field [show_from].');

it('translates the labels of a YAML filter and takes its default', function (): void {
    app('translator')->addLines(['*.Zz Open' => 'Zz Offen', '*.Zz Status' => 'Zz Zustand'], 'de');
    app()->setLocale('de');

    $filter = ListFilter::fromArray([
        'label' => 'Zz Status',
        'field' => 'status',
        'default' => 'open',
        'options' => [
            ['value' => 'open', 'label' => 'Zz Open'],
            ['value' => 'done', 'label' => 'Done'],
        ],
    ], translate: true);

    expect($filter->label)->toBe('Zz Zustand')
        ->and($filter->defaultValue())->toBe('open')
        ->and($filter->resolvedOptions())->toBe(['open' => 'Zz Offen', 'done' => 'Done']);
});

it('takes its options from a picklist, none from an unknown one', function (): void {
    app(PicklistRegistryService::class)->register('zzFilterStates', fn(): array => [
        ['value' => 'a', 'label' => 'Alpha'],
        ['value' => 'b', 'label' => 'Beta'],
    ]);

    $filter = ListFilter::fromArray(['label' => 'State', 'field' => 'state', 'options' => ['picklist' => 'zzFilterStates']]);
    $unknown = ListFilter::fromArray(['label' => 'State', 'field' => 'state', 'options' => ['picklist' => 'zzNoSuchProvider']]);

    expect($filter->resolvedOptions())->toBe(['a' => 'Alpha', 'b' => 'Beta'])
        ->and($unknown->resolvedOptions())->toBe([]);
});
