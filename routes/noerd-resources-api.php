<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Noerd\Helpers\RestFeature;
use Noerd\Middleware\EnsureFeatureEnabled;
use Noerd\Resources\Api\ActAsResourceApiUser;
use Noerd\Resources\Api\AnswerJson;
use Noerd\Resources\Api\MembershipTokens;
use Noerd\Resources\Api\ResourceApiController;
use Noerd\Resources\Api\ThrottleAddress;
use Noerd\Resources\ResourceChannelLimits;

/*
 | The REST API of every resource that opens it, as the person behind the token: its records only — no actions,
 | dialogs, lookups or tools of custom pages, which exist on the screen, over MCP and for agents.
 */
$apiMiddleware = [
    AnswerJson::class,
    EnsureFeatureEnabled::ALIAS . ':' . RestFeature::NAME,
    ThrottleAddress::class,
    'api',
    'auth:' . MembershipTokens::GUARD,
    ActAsResourceApiUser::class,
    'throttle:' . ResourceChannelLimits::API_LIMITER,
];

Route::middleware($apiMiddleware)
    ->prefix(config('noerd.resources.api.prefix', 'api/resources'))
    ->name('noerd.resources.')
    ->group(function (): void {
        Route::get('{plural}', [ResourceApiController::class, 'index'])->name('index');
        Route::post('{plural}', [ResourceApiController::class, 'store'])->name('store');
        Route::get('{plural}/schema', [ResourceApiController::class, 'schema'])->name('schema');
        Route::get('{plural}/options/{field}', [ResourceApiController::class, 'options'])->name('options');
        Route::post('{plural}/preview/{field}', [ResourceApiController::class, 'preview'])->name('preview');
        Route::get('{plural}/{id}', [ResourceApiController::class, 'show'])->where('id', '[A-Za-z0-9_-]+')->name('show');
        Route::match(['put', 'patch'], '{plural}/{id}', [ResourceApiController::class, 'update'])->where('id', '[A-Za-z0-9_-]+')->name('update');
        Route::delete('{plural}/{id}', [ResourceApiController::class, 'destroy'])->where('id', '[A-Za-z0-9_-]+')->name('destroy');
    });
