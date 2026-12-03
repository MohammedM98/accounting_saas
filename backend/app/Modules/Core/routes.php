<?php

use App\Modules\Core\Http\Controllers\RegisterController;
use App\Modules\Core\Http\Controllers\SessionController;
use Illuminate\Support\Facades\Route;

/*
| The Core module's /api/v1 routes, loaded inside the group of routes/api.php: sign-in, the
| company and the user (PK-01-P3-02 to P3-04 add them).
*/

Route::post('register', RegisterController::class)->middleware('throttle:register');
Route::post('login', [SessionController::class, 'store'])->middleware('throttle:login');
Route::post('logout', [SessionController::class, 'destroy']);
