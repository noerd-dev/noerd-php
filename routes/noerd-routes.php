<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Noerd\Enums\OutsideChannels;
use Noerd\Helpers\RoutePrefix;
use Noerd\Http\Controllers\AppsController;
use Noerd\Http\Controllers\Auth\ForgotPasswordController;
use Noerd\Http\Controllers\Auth\LoginController;
use Noerd\Http\Controllers\Auth\LogoutController;
use Noerd\Http\Controllers\Auth\ResetPasswordController;
use Noerd\Http\Controllers\BrandStylesheetController;
use Noerd\Http\Controllers\NoTenantController;
use Noerd\Http\Controllers\ShellStateController;
use Noerd\Http\Controllers\TenantSwitchAndOpenController;
use Noerd\Http\Controllers\TenantSwitchController;
use Noerd\Middleware\FollowTenantSelection;

/*
|--------------------------------------------------------------------------
| Core Routes
|--------------------------------------------------------------------------
|
| Every page of the core lives beneath a configurable URL prefix, which you
| may change via the "noerd.routes.prefix" option. Nothing of noerd sits at
| the root of the host application. Route names never carry the prefix.
|
*/

$prefix = RoutePrefix::path();

// The brand colors as a stylesheet: public, the sign-in screens need them too.
Route::get($prefix . '/brand.css', BrandStylesheetController::class)->name('noerd.brand.css');

Route::group(['prefix' => $prefix, 'middleware' => ['noerd-guest']], function (): void {
    Route::get('login', [LoginController::class, 'create'])->name('noerd.login');
    Route::post('login', [LoginController::class, 'store'])->name('noerd.login.store')->outsideChannels(OutsideChannels::Account);
    Route::get('forgot-password', [ForgotPasswordController::class, 'create'])->name('noerd.password.request');
    Route::post('forgot-password', [ForgotPasswordController::class, 'store'])->name('noerd.password.email')->outsideChannels(OutsideChannels::Account);
    Route::get('reset-password/{token}', [ResetPasswordController::class, 'create'])->name('noerd.password.reset');
    Route::post('reset-password', [ResetPasswordController::class, 'store'])->middleware('throttle:6,1,noerd-password-reset')->name('noerd.password.update')->outsideChannels(OutsideChannels::Account);
});

/*
| A person without a tenant is signed in but belongs nowhere: these two
| routes skip the membership check of the "noerd" group.
*/
Route::group(['prefix' => $prefix, 'middleware' => ['noerd-auth']], function (): void {
    Route::post('logout', LogoutController::class)->name('noerd.logout')->outsideChannels(OutsideChannels::Account);
    Route::get('no-tenant', NoTenantController::class)->name('noerd.no-tenant');
});

Route::group(['prefix' => $prefix, 'middleware' => ['noerd']], function (): void {
    Route::get('apps', [AppsController::class, 'index'])->name('noerd.apps');
    Route::post('apps/{app}', [AppsController::class, 'open'])->name('noerd.apps.open')->outsideChannels(OutsideChannels::Shell);
    Route::post('tenant', TenantSwitchController::class)->withoutMiddleware(FollowTenantSelection::class)->name('noerd.tenants.switch')->outsideChannels(OutsideChannels::Shell);
    Route::post('tenant/open', TenantSwitchAndOpenController::class)->withoutMiddleware(FollowTenantSelection::class)->name('noerd.tenants.switch-and-open')->outsideChannels(OutsideChannels::Shell);
    Route::post('shell/state', ShellStateController::class)->name('noerd.shell.state')->outsideChannels(OutsideChannels::Shell);
});
