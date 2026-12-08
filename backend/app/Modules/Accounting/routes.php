<?php

use App\Modules\Accounting\Http\Controllers\AccountController;
use App\Modules\Accounting\Http\Controllers\AccountExportController;
use App\Modules\Accounting\Http\Controllers\CurrencyController;
use Illuminate\Support\Facades\Route;

/*
| The Accounting module's /api/v1 routes, loaded inside the group of routes/api.php: the chart of
| accounts, currencies and fiscal periods (PK-04). An {id} is digits only, so /accounts/export never
| reaches the show route.
*/

// An {account} is read inside the company; the platform owner gets 403 (the binding is in AppServiceProvider).
Route::get('accounts', [AccountController::class, 'index']);
// The whole chart as a file (screens S1, point 2), on accounts.view.
Route::get('accounts/export', [AccountExportController::class, 'export']);
Route::get('accounts/{account}', [AccountController::class, 'show'])->whereNumber('account');
Route::post('accounts', [AccountController::class, 'store']);
Route::put('accounts/{account}', [AccountController::class, 'update'])->whereNumber('account');
Route::post('accounts/{account}/deactivate', [AccountController::class, 'deactivate'])->whereNumber('account');
Route::post('accounts/{account}/activate', [AccountController::class, 'activate'])->whereNumber('account');
Route::delete('accounts/{account}', [AccountController::class, 'destroy'])->whereNumber('account');

// The currencies of S2-03: listed by every user of the company, written on currencies.manage; a {currency} is read inside the company.
Route::get('currencies', [CurrencyController::class, 'index']);
Route::post('currencies', [CurrencyController::class, 'store']);
Route::put('currencies/{currency}', [CurrencyController::class, 'update'])->whereNumber('currency');
Route::post('currencies/{currency}/deactivate', [CurrencyController::class, 'deactivate'])->whereNumber('currency');
Route::post('currencies/{currency}/activate', [CurrencyController::class, 'activate'])->whereNumber('currency');
