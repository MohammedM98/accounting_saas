<?php

use App\Modules\Platform\Http\Controllers\SubscriptionController;
use Illuminate\Support\Facades\Route;

/*
| The Platform module's /api/v1 routes, loaded inside the group of routes/api.php (PK-10). The
| company's own subscription page (S5-01) is singular, like /me: a company has one.
*/

Route::get('subscription', [SubscriptionController::class, 'show']);
Route::post('subscription/renewal-request', [SubscriptionController::class, 'renewalRequest'])->middleware('throttle:renewal');
