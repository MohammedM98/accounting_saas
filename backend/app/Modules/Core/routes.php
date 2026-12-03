<?php

use App\Modules\Core\Http\Controllers\EmailVerificationController;
use App\Modules\Core\Http\Controllers\MeController;
use App\Modules\Core\Http\Controllers\RegisterController;
use App\Modules\Core\Http\Controllers\RoleController;
use App\Modules\Core\Http\Controllers\SessionController;
use App\Modules\Core\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

/*
| The Core module's /api/v1 routes, loaded inside the group of routes/api.php: sign-in, the
| company and the user.
*/

Route::post('register', RegisterController::class)->middleware('throttle:register');
Route::post('login', [SessionController::class, 'store'])->middleware('throttle:login');
Route::post('logout', [SessionController::class, 'destroy']);
Route::get('me', MeController::class);
Route::get('roles', [RoleController::class, 'index']);
Route::get('users', [UserController::class, 'index']);
Route::post('users', [UserController::class, 'store']);
Route::get('users/{user}', [UserController::class, 'show']);
Route::put('users/{user}', [UserController::class, 'update']);
Route::post('users/{user}/deactivate', [UserController::class, 'deactivate']);
Route::post('users/{user}/activate', [UserController::class, 'activate']);
Route::delete('users/{user}/two-factor', [UserController::class, 'resetTwoFactor']);
Route::post('email/verification-notification', [EmailVerificationController::class, 'resend'])->middleware('throttle:verification');
// Public (SB-01) and signed: the link of the VerifyEmail notification, valid 60 minutes. The
// controller checks the signature, so a bad link redirects instead of answering 403 (decision 46).
Route::get('email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
    ->name('verification.verify');
