<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\GameController;
use App\Http\Controllers\TeamController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

Route::post('login', [AuthController::class, 'login'])->middleware('throttle:5,1');
Route::middleware('auth:sanctum')->group(function () {
    Route::get('me', [AuthController::class, 'me']);
    Route::post('logout', [AuthController::class, 'logout']);
    Route::apiResource('users', UserController::class)->only(['index', 'store', 'update']);
    Route::apiResource('teams', TeamController::class)->only(['index', 'store']);
    Route::apiResource('games', GameController::class)->only(['index', 'show', 'store', 'update']);
});
