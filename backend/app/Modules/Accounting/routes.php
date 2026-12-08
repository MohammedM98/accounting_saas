<?php

use App\Modules\Accounting\Http\Controllers\AccountController;
use App\Modules\Accounting\Models\Account;
use App\Support\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Route;

/*
| The Accounting module's /api/v1 routes, loaded inside the group of routes/api.php: the chart of
| accounts, currencies and fiscal periods (PK-04). An {id} is digits only, so /accounts/export never
| reaches the show route.
*/

// An {account} is read inside the company; the platform owner gets 403, as for {branch}.
Route::bind('account', fn (string $id) => app(TenantContext::class)->has()
    ? Account::query()->findOrFail($id)
    : throw new AuthorizationException);
Route::get('accounts', [AccountController::class, 'index']);
Route::get('accounts/{account}', [AccountController::class, 'show'])->whereNumber('account');
