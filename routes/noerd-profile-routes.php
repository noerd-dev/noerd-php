<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Noerd\Helpers\RoutePrefix;
use Noerd\Http\Controllers\Profile\ProfileController;
use Noerd\Http\Controllers\Profile\ProfileDeleteController;
use Noerd\Http\Controllers\Profile\ProfileLanguageController;
use Noerd\Http\Controllers\Profile\ProfileTenantsController;
use Noerd\Middleware\RefuseImpersonation;

/*
|--------------------------------------------------------------------------
| Profile Routes
|--------------------------------------------------------------------------
|
| The person's own account.
|
*/

Route::group(['prefix' => RoutePrefix::path('profile'), 'middleware' => ['noerd', 'noerd.profile']], function (): void {
    Route::get('/', [ProfileController::class, 'show'])->name('noerd.profile');
    Route::put('/', [ProfileController::class, 'update'])->name('noerd.profile.update');
    Route::get('email', [ProfileController::class, 'confirmAddress'])->middleware(['signed:relative', RefuseImpersonation::ALIAS, 'throttle:6,1,noerd-email'])->name('noerd.profile.email.confirm');
    Route::put('password', [ProfileController::class, 'password'])->middleware('throttle:6,1,noerd-password')->name('noerd.profile.password.update');

    Route::get('language', [ProfileLanguageController::class, 'show'])->name('noerd.profile.language');
    Route::put('language', [ProfileLanguageController::class, 'updateLanguage'])->name('noerd.profile.language.update');
    Route::put('locale', [ProfileLanguageController::class, 'updateLocale'])->name('noerd.profile.locale.update');

    Route::get('tenants', ProfileTenantsController::class)->middleware('noerd.feature:multipleTenants')->name('noerd.profile.tenants');

    Route::get('delete-account', [ProfileDeleteController::class, 'show'])->middleware('noerd.feature:accountDeletion')->name('noerd.profile.account.delete');
    Route::delete('delete-account', [ProfileDeleteController::class, 'destroy'])->middleware(['noerd.feature:accountDeletion', 'throttle:6,1,noerd-account'])->name('noerd.profile.account.destroy');
});
