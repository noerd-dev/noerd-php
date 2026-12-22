<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Services\FeatureRegistryService;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->actingAs(NoerdUser::factory()->adminUser()->create());
});

it('answers 404 on the tenant pages while tenants are off and one exists', function (string $route): void {
    config(['noerd.tenants.enabled' => false]);

    $this->get(route($route))->assertNotFound();
})->with(['noerd.tenants.index', 'noerd.profile.tenants']);

it('answers the tenant pages while several tenants exist, whatever the switch says', function (string $route): void {
    config(['noerd.tenants.enabled' => false]);
    NoerdTenant::factory()->create();

    $this->get(route($route))->assertOk();
})->with(['noerd.tenants.index', 'noerd.profile.tenants']);

it('closes a route behind a feature that is off and opens it while on', function (): void {
    $enabled = false;
    app(FeatureRegistryService::class)->register('zzFeature', function () use (&$enabled): bool {
        return $enabled;
    });
    Route::middleware('noerd.feature:zzFeature')->get('zz-feature', fn(): string => 'open');

    $this->get('/zz-feature')->assertNotFound();

    $enabled = true;
    $this->get('/zz-feature')->assertOk()->assertSee('open');
});

it('closes a route behind a feature nobody registered', function (): void {
    Route::middleware('noerd.feature:zzUnknown')->get('zz-unknown', fn(): string => 'open');

    $this->get('/zz-unknown')->assertNotFound();
});
