<?php

use App\Http\Controllers\EventAdminController;
use App\Http\Controllers\EventPublicController;
use Illuminate\Support\Facades\Route;

Route::get('events/files/{filePath}', [EventPublicController::class, 'serveFile'])
    ->where('filePath', '.+');

Route::prefix('events/{event_id}')->group(function () {
    Route::get('/', [EventPublicController::class, 'show']);
    Route::post('/join', [EventPublicController::class, 'join']);
    Route::post('/participants/{part_id}/access', [EventPublicController::class, 'access']);
    Route::put('/participants/{part_id}/wishlist', [EventPublicController::class, 'updateWishlist']);
    Route::put('/participants/{part_id}/password', [EventPublicController::class, 'setPassword']);

    Route::prefix('admin')->group(function () {
        Route::post('/login', [EventAdminController::class, 'login']);
        Route::get('/dashboard', [EventAdminController::class, 'dashboard']);
        Route::post('/generate', [EventAdminController::class, 'generate']);
        Route::patch('/lock', [EventAdminController::class, 'toggleLock']);
        Route::patch('/giftee-nickname-visibility', [EventAdminController::class, 'toggleShowGifteeNickname']);
        Route::post('/close', [EventAdminController::class, 'closeEvent']);
        Route::post('/upload', [EventAdminController::class, 'uploadBranding']);
    });
});
