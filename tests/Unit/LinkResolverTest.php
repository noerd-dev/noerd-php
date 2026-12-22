<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Noerd\Presenters\LinkResolver;
use Noerd\Tests\TestCase;

uses(TestCase::class);

it('takes a fixed address as it is', function (): void {
    expect(LinkResolver::fromYaml(['url' => 'https://example.com/help', 'in' => 'tab']))
        ->toBe(['url' => 'https://example.com/help', 'modal' => false, 'newTab' => true]);
});

it('reads the address off the record, and leads nowhere while it holds none', function (): void {
    expect(LinkResolver::fromYaml(['url' => '$record.source_url', 'in' => 'tab'], ['record' => ['source_url' => '/media/file/4']]))
        ->toBe(['url' => '/media/file/4', 'modal' => false, 'newTab' => true])
        ->and(LinkResolver::fromYaml(['url' => '$record.source_url'], ['record' => ['source_url' => null]]))->toBeNull()
        ->and(LinkResolver::fromYaml(['url' => '$record.source_url'], []))->toBeNull();
});

describe('a target that is a route', function (): void {
    beforeEach(function (): void {
        Route::get('zz-links', fn(): string => 'ok')->name('zz.links.index');
        Route::get('zz-links/new', fn(): string => 'ok')->name('zz.links.create');
        Route::get('zz-links/{modelId}/{tab?}', fn(): string => 'ok')->name('zz.links.edit');
        Route::get('zz-lone/{modelId}', fn(): string => 'ok')->name('zz.lone.edit');
        Route::getRoutes()->refreshNameLookups();
    });

    it('opens where `in:` says, else where the place opens its targets', function (array $config, string $in, bool $modal, bool $newTab): void {
        expect(LinkResolver::fromYaml(['route' => 'zz.links.index', ...$config], in: $in))->toBe(['url' => '/zz-links', 'modal' => $modal, 'newTab' => $newTab]);
    })->with([
        'a button' => [[], 'modal', true, false],
        'the navigation' => [[], 'page', false, false],
        'modal' => [['in' => 'modal'], 'page', true, false],
        'page' => [['in' => 'page'], 'modal', false, false],
        'tab' => [['in' => 'tab'], 'modal', false, true],
    ]);

    it('fills the arguments from the record and leaves out empty ones', function (): void {
        $config = ['route' => 'zz.links.edit', 'arguments' => ['modelId' => '$owner.id', 'kind' => 'fixed', 'other' => '$missing']];

        expect(LinkResolver::fromYaml($config, ['owner' => ['id' => 7]])['url'])->toBe('/zz-links/7?kind=fixed');
    });

    it('leads to the form of a new record while there is none', function (): void {
        expect(LinkResolver::url('zz.links.edit', ['modelId' => null, 'kind' => 'a']))->toBe('/zz-links/new?kind=a')
            ->and(LinkResolver::url('zz.lone.edit'))->toBeNull()
            ->and(LinkResolver::url('zz.unknown'))->toBeNull();
    });

    it('links a lookup only where it is offered, always in a new tab', function (): void {
        Route::get('zz-links/{modelId}/lookups/{lookup}', fn(): string => 'ok')->name('zz.links.lookup');
        Route::get('zz-links/lookups/{lookup}', fn(): string => 'ok')->name('zz.links.type-lookup');
        Route::getRoutes()->refreshNameLookups();
        $entry = ['lookup' => 'print_zz', 'arguments' => ['format' => '$format']];
        $link = fn(array $offered, ?string $base, ?string $id): ?array => LinkResolver::ofLookup($entry, $offered, $base, $id, ['format' => 'a4'], ['scope_id' => 3]);

        expect($link(['print_zz'], 'zz.links', '5'))->toBe(['url' => '/zz-links/5/lookups/print_zz?format=a4&scope_id=3', 'modal' => false, 'newTab' => true])
            ->and($link(['print_zz'], 'zz.links', null)['url'])->toBe('/zz-links/lookups/print_zz?format=a4&scope_id=3')
            ->and($link([], 'zz.links', '5'))->toBeNull()
            ->and($link(['print_zz'], null, '5'))->toBeNull();
    });
});
