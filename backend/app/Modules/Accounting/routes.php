<?php

use App\Modules\Accounting\Http\Controllers\AccountController;
use Illuminate\Support\Facades\Route;

/*
| The Accounting module's /api/v1 routes, loaded inside the group of routes/api.php: the chart of
| accounts, currencies and fiscal periods (PK-04). An {id} is digits only, so /accounts/export never
| reaches the show route.
*/

// An {account} is read inside the company; the platform owner gets 403 (the binding is in AppServiceProvider).
Route::get('accounts', [AccountController::class, 'index']);
Route::get('accounts/{account}', [AccountController::class, 'show'])->whereNumber('account');
Route::post('accounts', [AccountController::class, 'store']);
Route::put('accounts/{account}', [AccountController::class, 'update'])->whereNumber('account');
Route::post('accounts/{account}/deactivate', [AccountController::class, 'deactivate'])->whereNumber('account');
Route::post('accounts/{account}/activate', [AccountController::class, 'activate'])->whereNumber('account');
Route::delete('accounts/{account}', [AccountController::class, 'destroy'])->whereNumber('account');
