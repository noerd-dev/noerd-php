<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Noerd\Helpers\Tenancy;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Shell\ShellRegistry;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('lets only an administrator create a further tenant, and only while one is allowed', function (bool $multiple, bool $expected): void {
    config(['noerd.tenants.enabled' => $multiple]);

    $admin = NoerdUser::factory()->adminUser()->create();
    $member = NoerdUser::factory()->create();

    expect(Tenancy::mayCreateTenant($admin))->toBe($expected)
        ->and(Tenancy::mayCreateTenant($member))->toBeFalse()
        ->and(Tenancy::mayCreateTenant(null))->toBeFalse();
})->with([
    'allowed' => [true, true],
    'not allowed' => [false, false],
]);

it('shows the switcher while there is something to switch to or a page to create a tenant on', function (): void {
    $admin = NoerdUser::factory()->adminUser()->create();
    $member = NoerdUser::factory()->create();

    $member->tenants()->attach(NoerdTenant::factory()->count(2)->create()->modelKeys());

    expect(Tenancy::showsSwitcher($admin))->toBeFalse()
        ->and(Tenancy::showsSwitcher($member))->toBeTrue();

    app(ShellRegistry::class)->tenantCreation(fn(NoerdUser $user): string => '/zz/new-tenant');

    expect(Tenancy::showsSwitcher($admin))->toBeTrue();

    config(['noerd.tenants.enabled' => false]);

    expect(Tenancy::showsSwitcher($admin))->toBeFalse()
        ->and(Tenancy::showsSwitcher($member))->toBeTrue();
});

it('speaks of tenants while there are several or a further one is allowed', function (bool $allowed, int $tenants, bool $expected): void {
    config(['noerd.tenants.enabled' => $allowed]);
    NoerdTenant::factory()->count($tenants)->create();

    expect(Tenancy::multiple())->toBe($expected);
})->with([
    'one, no further one' => [false, 1, false],
    'one, a further one allowed' => [true, 1, true],
    'several, no further one' => [false, 2, true],
]);
