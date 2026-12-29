<?php

use App\Modules\Trade\Http\Controllers\CashAccountController;
use App\Modules\Trade\Http\Controllers\InvoiceApproveController;
use App\Modules\Trade\Http\Controllers\InvoiceController;
use App\Modules\Trade\Http\Controllers\InvoiceExportController;
use App\Modules\Trade\Http\Controllers\InvoicePreviewController;
use App\Modules\Trade\Http\Controllers\PartnerController;
use App\Modules\Trade\Http\Controllers\PartnerExportController;
use Illuminate\Support\Facades\Route;

/*
| The Trade module's /api/v1 routes, loaded inside the group of routes/api.php (PK-06). A {partner} is
| read inside the company, and so are a {cashAccount} and an {invoice} (the bindings are in AppServiceProvider).
*/

// The parties of S3-01 and S3-02: the list, one party and the list's file on partners.view (PK-06-P3-04),
// the writes on partners.manage (PK-06-P3-03).
Route::get('partners', [PartnerController::class, 'index']);
Route::get('partners/export', [PartnerExportController::class, 'partners'])->middleware(['throttle:pdf-export', 'throttle:excel-export']);
Route::get('partners/{partner}', [PartnerController::class, 'show'])->whereNumber('partner');
Route::post('partners', [PartnerController::class, 'store']);
Route::put('partners/{partner}', [PartnerController::class, 'update'])->whereNumber('partner');
Route::post('partners/{partner}/deactivate', [PartnerController::class, 'deactivate'])->whereNumber('partner');
Route::post('partners/{partner}/activate', [PartnerController::class, 'activate'])->whereNumber('partner');
Route::delete('partners/{partner}', [PartnerController::class, 'destroy'])->whereNumber('partner');

// The cash boxes and banks of S3-04 (PK-06-P3-05): the list for cash-accounts.manage and the voucher and cheque pickers, the writes on cash-accounts.manage.
Route::get('cash-accounts', [CashAccountController::class, 'index']);
Route::post('cash-accounts', [CashAccountController::class, 'store']);
Route::put('cash-accounts/{cashAccount}', [CashAccountController::class, 'update'])->whereNumber('cashAccount');
Route::post('cash-accounts/{cashAccount}/deactivate', [CashAccountController::class, 'deactivate'])->whereNumber('cashAccount');
Route::post('cash-accounts/{cashAccount}/activate', [CashAccountController::class, 'activate'])->whereNumber('cashAccount');
Route::delete('cash-accounts/{cashAccount}', [CashAccountController::class, 'destroy'])->whereNumber('cashAccount');

// The invoices and returns of S3-05 to S3-11 (PK-07-P3-03): the lists, their file, the prints (PK-07-P3-05) and one invoice on
// invoices.view; the drafts and the preview on invoices.create; the approval on invoices.approve (PK-07-P3-04).
Route::get('invoices', [InvoiceController::class, 'index']);
Route::get('invoices/export', [InvoiceExportController::class, 'invoices'])->middleware(['throttle:pdf-export', 'throttle:excel-export']);
Route::get('invoices/print', [InvoiceExportController::class, 'ticked'])->middleware('throttle:pdf-export');
Route::get('invoices/{invoice}/export', [InvoiceExportController::class, 'invoice'])->whereNumber('invoice')->middleware(['throttle:pdf-export', 'throttle:excel-export']);
Route::post('invoices/preview', [InvoicePreviewController::class, 'preview']);
Route::get('invoices/{invoice}', [InvoiceController::class, 'show'])->whereNumber('invoice');
Route::post('invoices', [InvoiceController::class, 'store']);
Route::put('invoices/{invoice}', [InvoiceController::class, 'update'])->whereNumber('invoice');
Route::delete('invoices/{invoice}', [InvoiceController::class, 'destroy'])->whereNumber('invoice');
Route::post('invoices/{invoice}/approve', [InvoiceApproveController::class, 'approve'])->whereNumber('invoice');
