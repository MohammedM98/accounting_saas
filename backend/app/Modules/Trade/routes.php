<?php

use App\Modules\Trade\Http\Controllers\PartnerController;
use App\Modules\Trade\Http\Controllers\PartnerExportController;
use Illuminate\Support\Facades\Route;

/*
| The Trade module's /api/v1 routes, loaded inside the group of routes/api.php (PK-06). A {partner} is
| read inside the company (the binding is in AppServiceProvider).
*/

// The parties of S3-01 and S3-02: the list, one party and the list's file on partners.view (PK-06-P3-04),
// the writes on partners.manage (PK-06-P3-03).
Route::get('partners', [PartnerController::class, 'index']);
Route::get('partners/export', [PartnerExportController::class, 'partners']);
Route::get('partners/{partner}', [PartnerController::class, 'show'])->whereNumber('partner');
Route::post('partners', [PartnerController::class, 'store']);
Route::put('partners/{partner}', [PartnerController::class, 'update'])->whereNumber('partner');
Route::post('partners/{partner}/deactivate', [PartnerController::class, 'deactivate'])->whereNumber('partner');
Route::post('partners/{partner}/activate', [PartnerController::class, 'activate'])->whereNumber('partner');
Route::delete('partners/{partner}', [PartnerController::class, 'destroy'])->whereNumber('partner');
