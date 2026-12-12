<?php

use Illuminate\Support\Facades\Route;

Route::get('/{path?}', function () {
    $index = public_path('index.html');
    abort_unless(is_file($index), 503, 'Сначала соберите фронтенд: scripts/build.ps1');

    return response()->file($index);
})->where('path', '^(?!api(?:/|$)|sanctum(?:/|$)).*');
