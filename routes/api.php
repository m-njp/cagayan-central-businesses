<?php

use App\Http\Controllers\PublicBusinessApiController;
use Illuminate\Support\Facades\Route;

// Public read-only API v1 with no keys (D51): approved records and public fields only (privacy-rules.md, P8, P15).
// Responses carry no cookie, so the edge may cache them for five minutes.
Route::prefix('v1')->name('public.api.')->middleware(['throttle:public-api', 'cache.headers:public;max_age=300;etag'])->group(function () {
    Route::get('businesses', [PublicBusinessApiController::class, 'index'])->name('businesses.index');
    Route::get('businesses/{business:public_id}', [PublicBusinessApiController::class, 'show'])->whereUuid('business')->name('businesses.show');
});
