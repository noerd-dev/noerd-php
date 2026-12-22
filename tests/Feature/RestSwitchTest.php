<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Noerd\Helpers\RestFeature;
use Noerd\Resources\Api\MembershipTokens;
use Noerd\Tests\Support\UsesScreenItems;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, UsesScreenItems::class);

beforeEach(fn() => writeScreenYaml('zzscreen::zz-screen-items-list', ['columns' => [['field' => 'title', 'label' => 'Title']]]));

it('closes the REST API while it is switched off and keeps the tokens', function (): void {
    $user = createNoerdUserForApp('ZZSCREEN');
    $token = MembershipTokens::issue($user, (int) $user->selected_tenant_id);
    $list = function () use ($token) {
        Auth::forgetGuards();

        return $this->withToken($token)->get('/api/resources/zz_screen_items');
    };

    $list()->assertOk();

    config(['noerd.resources.api.enabled' => false]);
    $list()->assertNotFound()->assertHeader('Content-Type', 'application/json');

    config(['noerd.resources.api.enabled' => true]);
    $list()->assertOk();
});

it('answers 404 before it asks for a token while it is switched off', function (): void {
    $this->getJson('/api/resources/zz_screen_items')->assertUnauthorized();

    config(['noerd.resources.api.enabled' => false]);

    $this->getJson('/api/resources/zz_screen_items')->assertNotFound();
    $this->postJson('/api/resources/zz_screen_items', ['title' => 'Zz'])->assertNotFound();
});

it('puts every route of the REST API behind the switch', function (): void {
    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn(RoutingRoute $route): bool => str_starts_with($route->uri(), 'api/resources'));

    expect($routes)->not->toBeEmpty()
        ->and($routes->reject(fn(RoutingRoute $route): bool => in_array('noerd.feature:' . RestFeature::NAME, $route->gatherMiddleware(), true)))->toBeEmpty();
});

it('is on in a config that does not name the switch', function (): void {
    config(['noerd.resources.api' => ['prefix' => 'api/resources']]);

    expect(RestFeature::enabled())->toBeTrue();
});
