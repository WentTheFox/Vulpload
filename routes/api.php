<?php

use App\Http\Controllers\Api\UploadApiController;
use Illuminate\Support\Facades\Route;

// The paths below are part of the public API contract and must stay stable.
Route::post('/upload', [UploadApiController::class, 'upload'])->name('uploads.upload');
Route::post('/upload/{key}', [UploadApiController::class, 'uploadByKey'])->name('uploads.uploadByKey');
Route::delete('/upload/{deleteKey}', [UploadApiController::class, 'deleteByKey'])->name('uploads.delete');
