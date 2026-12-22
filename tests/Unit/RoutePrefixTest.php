<?php

declare(strict_types=1);

use Noerd\Helpers\RoutePrefix;
use Noerd\Tests\TestCase;

uses(TestCase::class);

it('builds URIs below the configured prefix', function (): void {
    config(['noerd.routes.prefix' => '/backend/']);

    expect(RoutePrefix::prefix())->toBe('backend')
        ->and(RoutePrefix::path())->toBe('backend')
        ->and(RoutePrefix::path('setup'))->toBe('backend/setup')
        ->and(RoutePrefix::path('/profile/tenants/'))->toBe('backend/profile/tenants');
});

it('builds root URIs when the prefix is empty', function (): void {
    config(['noerd.routes.prefix' => '']);

    expect(RoutePrefix::path())->toBe('')
        ->and(RoutePrefix::path('setup'))->toBe('setup');
});

it('tells the paths of the noerd area apart from the screens of the apps', function (string $path, bool $owned): void {
    config(['noerd.routes.prefix' => 'noerd']);

    expect(RoutePrefix::owns($path))->toBe($owned);
})->with([
    'the prefix itself' => ['/noerd', true],
    'the apps overview' => ['/noerd/apps', true],
    'a setup page with a query' => ['/noerd/setup/users?page=2', true],
    'an app screen' => ['/crm/leads', false],
    'a path that only starts like the prefix' => ['/noerdish/apps', false],
]);

it('owns only the apps overview and the setup when the prefix is empty', function (): void {
    config(['noerd.routes.prefix' => '']);

    expect(RoutePrefix::owns('/apps'))->toBeTrue()
        ->and(RoutePrefix::owns('/setup/users'))->toBeTrue()
        ->and(RoutePrefix::owns('/crm/leads'))->toBeFalse();
});
