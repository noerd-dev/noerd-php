<?php

declare(strict_types=1);

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Noerd\Helpers\RoutePrefix;
use Noerd\Models\NoerdUser;
use Noerd\Providers\NoerdServiceProvider;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    Route::middleware(['noerd', 'noerd.app:zzapp'])
        ->get(RoutePrefix::path('zz-app-page'), fn(): string => 'OK')
        ->name('zz.app.page');
    $this->actingAs(NoerdUser::factory()->withExampleTenant()->create());
});

it('shows a person whose tenant does not run the app the error page with the reason', function (): void {
    $this->get(route('zz.app.page'))
        ->assertForbidden()
        ->assertInertia(fn(AssertableInertia $page) => $page
            ->component('noerd/Error')
            ->where('status', 403)
            ->where('type', 'app_not_assigned')
            ->where('appName', 'ZZAPP'));
});

it('answers an API client with JSON', function (): void {
    $this->getJson(route('zz.app.page'))
        ->assertForbidden()
        ->assertJson(['type' => 'app_not_assigned']);
});

it('leaves an error outside the noerd area to the respond callback of the host', function (): void {
    Route::middleware('web')->get('/zz-host-missing', fn() => abort(404));
    app(ExceptionHandler::class)->respondUsing(fn($response) => response('host', 418));
    (fn() => $this->bootErrorPages())->call(app()->getProvider(NoerdServiceProvider::class));

    $this->get('/zz-host-missing')->assertStatus(418)->assertContent('host');
    $this->get(route('zz.app.page'))->assertForbidden()->assertInertia(fn(AssertableInertia $page) => $page->component('noerd/Error'));
});
