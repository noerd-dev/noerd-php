<?php

declare(strict_types=1);

use Noerd\Presenters\DetailPresenter;
use Noerd\Tests\TestCase;

uses(TestCase::class);

it('hands date, datetime and time controls the shape they show', function (): void {
    config(['app.timezone' => 'Europe/Berlin']);

    $fields = [
        ['field' => 'published_at', 'type' => 'datetime'],
        ['type' => 'block', 'fields' => [
            ['field' => 'notified_at', 'type' => 'datetime', 'readOnly' => true],
            ['field' => 'starts_on', 'type' => 'date'],
            ['field' => 'opens', 'type' => 'time'],
        ]],
        ['field' => 'title', 'type' => 'text'],
    ];

    $values = DetailPresenter::inputValues($fields, [
        'published_at' => '2027-01-15T10:00:00+01:00',
        'notified_at' => '2027-01-15T09:00:00.000000Z',
        'starts_on' => '2027-01-15T00:00:00+01:00',
        'opens' => '08:30:00',
        'title' => '2027-01-15T10:00:00+01:00',
    ]);

    expect($values)->toBe([
        'published_at' => '2027-01-15T10:00',
        'notified_at' => '2027-01-15T10:00',
        'starts_on' => '2027-01-15',
        'opens' => '08:30',
        'title' => '2027-01-15T10:00:00+01:00',
    ]);
});

it('leaves empty and missing values alone', function (): void {
    $fields = [['field' => 'published_at', 'type' => 'datetime'], ['field' => 'ends_at', 'type' => 'datetime']];

    expect(DetailPresenter::inputValues($fields, ['published_at' => null]))->toBe(['published_at' => null]);
});
