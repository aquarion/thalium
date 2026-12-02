<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DocumentController;
use App\Http\Controllers\Api\LibraryController;
use App\Http\Controllers\Api\SearchController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:5,1,login');

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('logout', [AuthController::class, 'logout']);
        Route::post('token/refresh', [AuthController::class, 'refresh'])->middleware('throttle:10,1,refresh');
        Route::get('me', [AuthController::class, 'me']);

        Route::get('systems', [LibraryController::class, 'systems']);
        Route::get('systems/{system}/documents', [LibraryController::class, 'documents']);
        Route::get('document', [DocumentController::class, 'show']);
        Route::get('search', [SearchController::class, 'index']);
    });
});
