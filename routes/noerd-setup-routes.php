<?php

declare(strict_types=1);

use Illuminate\Routing\RedirectController;
use Illuminate\Support\Facades\Route;
use Noerd\Enums\OutsideChannels;
use Noerd\Helpers\RoutePrefix;
use Noerd\Http\Controllers\Setup\ImpersonationController;
use Noerd\Http\Controllers\Setup\LanguageSwitchController;
use Noerd\Http\Controllers\Setup\TenantAppsController;
use Noerd\Http\Controllers\Setup\UserDeleteController;
use Noerd\Http\Controllers\Setup\UserPasswordController;
use Noerd\Resources\Core\NoerdCollectionEntryResource;
use Noerd\Resources\Core\NoerdLanguageResource;
use Noerd\Resources\Core\NoerdTenantResource;
use Noerd\Resources\Core\NoerdUserResource;
use Noerd\Settings\SystemSettingsDefinition;

/*
|--------------------------------------------------------------------------
| Setup Routes
|--------------------------------------------------------------------------
|
| The administration of a tenant. Every controller checks the administrator
| again, because a page is also reached as a frame.
|
*/

Route::group(['prefix' => RoutePrefix::path('setup'), 'middleware' => ['noerd']], function (): void {
    Route::noerd('users', NoerdUserResource::class)->name('noerd.users');
    // A tenant is created and deleted on the console, never through its form.
    Route::noerd('tenants', NoerdTenantResource::class)->name('noerd.tenants')->except(['create', 'store', 'destroy'])->middleware('noerd.feature:multipleTenants');
    Route::noerd('languages', NoerdLanguageResource::class)->name('noerd.languages');
    Route::noerd('collections', NoerdCollectionEntryResource::class)->name('noerd.collections');
    Route::noerd('system-settings', SystemSettingsDefinition::class)->name('noerd.system-settings');
});

Route::group(['prefix' => RoutePrefix::path('setup'), 'middleware' => ['noerd', 'noerd.setup']], function (): void {
    Route::get('/', RedirectController::class)->defaults('destination', '/' . RoutePrefix::path('setup/users'))->defaults('status', 302)->name('noerd.setup');

    Route::get('users/{modelId}/password', [UserPasswordController::class, 'show'])->whereNumber('modelId')->name('noerd.users.password');
    Route::put('users/{modelId}/password', [UserPasswordController::class, 'update'])->whereNumber('modelId')->name('noerd.users.password.update')->outsideChannels(OutsideChannels::Administration);
    Route::get('users/{modelId}/delete-account', [UserDeleteController::class, 'show'])->whereNumber('modelId')->name('noerd.users.account.delete');
    Route::delete('users/{modelId}/delete-account', [UserDeleteController::class, 'destroy'])->whereNumber('modelId')->name('noerd.users.account.destroy')->outsideChannels(OutsideChannels::Administration);

    Route::get('tenant-apps', [TenantAppsController::class, 'show'])->name('noerd.tenant-apps');
    Route::post('tenant-apps/hidden', [TenantAppsController::class, 'hidden'])->name('noerd.tenant-apps.hidden')->outsideChannels(OutsideChannels::Administration);
    Route::post('tenant-apps/order', [TenantAppsController::class, 'order'])->name('noerd.tenant-apps.order')->outsideChannels(OutsideChannels::Administration);

    // The language translatable fields are edited in, for this session.
    Route::post('languages/select', LanguageSwitchController::class)->name('noerd.languages.select')->outsideChannels(OutsideChannels::Shell);
});

// Outside the setup area: the impersonated person is rarely an administrator.
Route::post(RoutePrefix::path('impersonation/stop'), [ImpersonationController::class, 'stop'])
    ->middleware(['noerd'])
    ->name('noerd.impersonation.stop')->outsideChannels(OutsideChannels::Shell);
