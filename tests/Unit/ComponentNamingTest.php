<?php

declare(strict_types=1);

use Noerd\Helpers\ComponentNaming;
use Noerd\Tests\TestCase;

uses(TestCase::class);

it('pairs a list with its detail and keeps the namespace', function (string $list, ?string $detail): void {
    expect(ComponentNaming::pairedDetail($list))->toBe($detail);
})->with([
    'plain' => ['customers-list', 'customer-detail'],
    'namespaced' => ['sales::orders-list', 'sales::order-detail'],
    'not a list' => ['dashboard', null],
]);

it('splits a component name into namespace, owner app and YAML path', function (): void {
    expect(ComponentNaming::withoutNamespace('sales::orders.order-detail'))->toBe('orders.order-detail')
        ->and(ComponentNaming::withoutNamespace('order-detail'))->toBe('order-detail')
        ->and(ComponentNaming::ownerApp('Sales::orders-list'))->toBe('sales')
        ->and(ComponentNaming::ownerApp('orders-list'))->toBeNull()
        ->and(ComponentNaming::detailSubPath('sales::orders.order-detail'))->toBe('orders' . DIRECTORY_SEPARATOR . 'order-detail')
        ->and(ComponentNaming::bareName('sales::orders.open-orders-list'))->toBe('open-orders-list');
});
