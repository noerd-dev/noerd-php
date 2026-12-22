<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Noerd\Exceptions\StepNotOfferedException;
use Noerd\Helpers\AccessHelper;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceGateway;
use Noerd\Resources\ResourceRegistry;
use Noerd\Tests\Support\ScreenOnly\Lookups\ZzItemTitleLength;
use Noerd\Tests\Support\ServesScreenItems;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, ServesScreenItems::class);

beforeEach(function (): void {
    actingAsNoerdUserForApp('ZZSCREEN');
    $this->writeItemList(['searchableColumns' => ['title'], 'lookups' => ['zz_open_item_count', 'zz_item_status_totals']]);
    $this->writeItemDetail(['relations' => [['label' => 'Letters', 'icon' => 'type', 'count' => ['lookup' => 'zz_item_title_length', 'arguments' => ['factor' => 2]]]]]);

    $this->gateway = app(ResourceGateway::class);
    $this->item = $this->screenItem('Kettle');
    $this->screenItem('Done', ['status' => 'done']);
    $this->titleLength = fn(array $parameters = []): mixed => $this->gateway->lookup('zz_screen_item', 'zz_item_title_length', $this->itemContext(), $this->item->id, $parameters);
});

it('finds the lookups of a resource in the folder Lookups next to its namespace', function (): void {
    $lookups = collect(app(ResourceRegistry::class)->get('zz_screen_item')->lookups())->keyBy('name');

    expect($lookups->keys()->all())->toEqualCanonicalizing(['zz_item_title_length', 'zz_open_item_count', 'zz_item_status_totals'])
        ->and($lookups['zz_item_title_length']->needsRecord)->toBeTrue()
        ->and($lookups['zz_item_title_length']->class)->toBe(ZzItemTitleLength::class)
        ->and($lookups['zz_open_item_count']->needsRecord)->toBeFalse();
});

it('answers the value of a lookup, of a record and of the type', function (): void {
    expect(($this->titleLength)(['factor' => 2]))->toBe(12)
        ->and($this->gateway->lookup('zz_screen_item', 'zz_open_item_count', $this->itemContext()))->toBe(1)
        ->and(collect($this->gateway->lookups('zz_screen_item', $this->itemContext()))->pluck('name')->all())
        ->toEqualCanonicalizing(['zz_item_title_length', 'zz_open_item_count', 'zz_item_status_totals']);
});

it('hands a list lookup the rows the list shows, narrowed by its search', function (): void {
    expect($this->gateway->lookup('zz_screen_item', 'zz_item_status_totals', $this->itemContext()))->toBe(['title' => '2'])
        ->and($this->gateway->lookup('zz_screen_item', 'zz_item_status_totals', $this->itemContext(), null, ['search' => 'Kett']))->toBe(['title' => '1']);
});

it('answers on the routes of the resource', function (): void {
    $this->routeItems();

    $this->getJson(route('zz.items.lookup', ['modelId' => $this->item->id, 'lookup' => 'zz_item_title_length', 'factor' => 2]))
        ->assertOk()
        ->assertExactJson(['data' => 12]);
    $this->getJson(route('zz.items.lookup', ['modelId' => $this->item->id, 'lookup' => 'unknown']))->assertNotFound();
});

it('refuses a lookup no screen names', function (): void {
    $this->writeItemDetail();

    ($this->titleLength)();
})->throws(StepNotOfferedException::class);

it('runs none for the REST API, which serves records only', function (): void {
    $this->gateway->lookup('zz_screen_item', 'zz_open_item_count', $this->itemContext(ResourceContext::API));
})->throws(StepNotOfferedException::class);

it('refuses a parameter outside its rules', function (): void {
    ($this->titleLength)(['factor' => 0]);
})->throws(ValidationException::class);

it('refuses an input the lookup does not take, which a screen leaves out', function (): void {
    $length = fn(string $channel): mixed => $this->gateway->lookup('zz_screen_item', 'zz_item_title_length', $this->itemContext($channel), $this->item->id, ['factor' => 2, 'faktor' => 3]);

    expect($length(ResourceContext::SCREEN))->toBe(12)
        ->and(fn() => $length(ResourceContext::MCP))->toThrow(ValidationException::class, 'Unknown name: faktor. Allowed: factor.');
});

it('runs for a person who may only read, and for nobody who may not', function (): void {
    allowOnlyReading();

    expect(($this->titleLength)())->toBe(6);

    Gate::define(AccessHelper::OBJECT_READ_GATE, fn(mixed ...$arguments): bool => false);

    expect(fn() => ($this->titleLength)())->toThrow(AuthorizationException::class);
});
