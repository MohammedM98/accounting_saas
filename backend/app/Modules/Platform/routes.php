<?php

use App\Modules\Platform\Http\Controllers\PlatformBlockController;
use App\Modules\Platform\Http\Controllers\PlatformCompanyController;
use App\Modules\Platform\Http\Controllers\PlatformDashboardController;
use App\Modules\Platform\Http\Controllers\PlatformPlanController;
use App\Modules\Platform\Http\Controllers\PlatformSubscriptionController;
use App\Modules\Platform\Http\Controllers\SubscriptionController;
use App\Modules\Platform\Http\Middleware\EnsurePlatformOwner;
use Illuminate\Support\Facades\Route;

/*
| The Platform module's /api/v1 routes, loaded inside the group of routes/api.php (PK-10). The
| company's own subscription page (S5-01) is singular, like /me: a company has one.
*/

Route::get('subscription', [SubscriptionController::class, 'show']);
Route::post('subscription/renewal-request', [SubscriptionController::class, 'renewalRequest'])->middleware('throttle:renewal');

// The platform owner's routes (S5-04 to S5-07): no company context, the platform owner only (SB-01).
Route::prefix('platform')->middleware(EnsurePlatformOwner::class)->group(function () {
    Route::get('dashboard', [PlatformDashboardController::class, 'show']);
    Route::get('companies', [PlatformCompanyController::class, 'index']);
    Route::get('companies/export', [PlatformCompanyController::class, 'export'])->middleware(['throttle:pdf-export', 'throttle:excel-export']);
    Route::get('companies/{id}', [PlatformCompanyController::class, 'show'])->whereNumber('id');
    Route::post('companies/{company}/subscriptions', [PlatformSubscriptionController::class, 'store'])->whereNumber('company');
    Route::post('companies/{company}/extend-trial', [PlatformSubscriptionController::class, 'extendTrial'])->whereNumber('company');
    Route::post('companies/{company}/suspend-subscription', [PlatformSubscriptionController::class, 'suspend'])->whereNumber('company');
    Route::post('companies/{company}/block', [PlatformBlockController::class, 'block'])->whereNumber('company');
    Route::post('companies/{company}/unblock', [PlatformBlockController::class, 'unblock'])->whereNumber('company');
    Route::get('plans', [PlatformPlanController::class, 'index']);
    Route::post('plans', [PlatformPlanController::class, 'store']);
    Route::put('plans/{plan}', [PlatformPlanController::class, 'update'])->whereNumber('plan');
    Route::post('plans/{plan}/deactivate', [PlatformPlanController::class, 'deactivate'])->whereNumber('plan');
    Route::post('plans/{plan}/activate', [PlatformPlanController::class, 'activate'])->whereNumber('plan');
    Route::delete('plans/{plan}', [PlatformPlanController::class, 'destroy'])->whereNumber('plan');
});
