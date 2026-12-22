<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Noerd\Enums\OutsideChannels;
use Noerd\Helpers\RoutePrefix;
use Noerd\Http\Controllers\Files\DownloadController;
use Noerd\Http\Controllers\Files\UploadController;

/*
|--------------------------------------------------------------------------
| File Routes
|--------------------------------------------------------------------------
|
| Where the upload fields of a form (image, file, dropzone) send a file
| while the form is open. An upload is temporary and belongs to the person
| and the tenant that sent it; saving the form stores it for good. A kept
| download is opened by its signed link, which a machine client follows too.
|
*/

Route::group(['prefix' => RoutePrefix::path('files'), 'middleware' => ['noerd']], function (): void {
    Route::post('uploads', [UploadController::class, 'store'])->middleware('throttle:60,1,noerd-uploads')->name('noerd.uploads.store')->outsideChannels(OutsideChannels::Shell);
    Route::delete('uploads/{upload}', [UploadController::class, 'destroy'])->middleware('throttle:120,1,noerd-upload-removals')->name('noerd.uploads.destroy')->outsideChannels(OutsideChannels::Shell);
});

Route::get(RoutePrefix::path('files/downloads/{download}'), [DownloadController::class, 'show'])
    ->middleware(['signed', 'throttle:120,1,noerd-downloads'])
    ->name('noerd.downloads.show');
