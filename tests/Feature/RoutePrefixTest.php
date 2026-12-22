<?php

declare(strict_types=1);

use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Noerd\Tests\TestCase;

uses(TestCase::class);

/**
 * @return Collection<int, RegisteredRoute>
 */
function zzCoreRoutes(): Collection
{
    return collect(Route::getRoutes()->getRoutes())
        ->filter(fn(RegisteredRoute $route): bool => str_starts_with($route->getActionName(), 'Noerd\\'));
}

it('leaves every route name without noerd. to the host application', function (): void {
    expect(zzCoreRoutes())->not->toBeEmpty()
        ->and(zzCoreRoutes()->map(fn(RegisteredRoute $route): ?string => $route->getName())->reject(fn(?string $name): bool => str_starts_with((string) $name, 'noerd.'))->all())->toBe([]);
});

it('leaves every address outside its prefix and the REST API to the host application', function (): void {
    expect(zzCoreRoutes()->map(fn(RegisteredRoute $route): string => $route->uri())->reject(fn(string $uri): bool => str_starts_with("{$uri}/", 'noerd/') || str_starts_with($uri, 'api/resources/'))->all())->toBe([]);
});
