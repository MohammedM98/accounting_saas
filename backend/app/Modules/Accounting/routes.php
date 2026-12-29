<?php

use App\Modules\Accounting\Http\Controllers\AccountController;
use App\Modules\Accounting\Http\Controllers\AccountExportController;
use App\Modules\Accounting\Http\Controllers\CostCenterController;
use App\Modules\Accounting\Http\Controllers\CurrencyController;
use App\Modules\Accounting\Http\Controllers\ExchangeRateController;
use App\Modules\Accounting\Http\Controllers\FiscalYearController;
use App\Modules\Accounting\Http\Controllers\GeneralLedgerController;
use App\Modules\Accounting\Http\Controllers\JournalEntryController;
use App\Modules\Accounting\Http\Controllers\JournalExportController;
use App\Modules\Accounting\Http\Controllers\JournalPostController;
use App\Modules\Accounting\Http\Controllers\JournalPreviewController;
use App\Modules\Accounting\Http\Controllers\PeriodController;
use App\Modules\Accounting\Http\Controllers\TaxController;
use App\Modules\Accounting\Http\Controllers\YearCloseController;
use Illuminate\Support\Facades\Route;

/*
| The Accounting module's /api/v1 routes, loaded inside the group of routes/api.php: the chart of
| accounts, currencies and fiscal periods (PK-04). An {id} is digits only, so /accounts/export and
| /exchange-rates/latest never reach a route of one record.
*/

// An {account} is read inside the company; the platform owner gets 403 (the binding is in AppServiceProvider).
Route::get('accounts', [AccountController::class, 'index']);
// The whole chart as a file (screens S1, point 2), on accounts.view.
Route::get('accounts/export', [AccountExportController::class, 'export'])->middleware(['throttle:pdf-export', 'throttle:excel-export']);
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

// The exchange rates of S2-03 on currencies.manage; latest also for the document forms. An {exchangeRate} is read inside the company.
Route::get('exchange-rates', [ExchangeRateController::class, 'index']);
Route::get('exchange-rates/latest', [ExchangeRateController::class, 'latest']);
Route::post('exchange-rates', [ExchangeRateController::class, 'store']);
Route::put('exchange-rates/{exchangeRate}', [ExchangeRateController::class, 'update'])->whereNumber('exchangeRate');
Route::delete('exchange-rates/{exchangeRate}', [ExchangeRateController::class, 'destroy'])->whereNumber('exchangeRate');

// The fiscal years of S2-04: listed by every user of the company (the year switch), created and deleted on periods.manage.
Route::get('fiscal-years', [FiscalYearController::class, 'index']);
Route::post('fiscal-years', [FiscalYearController::class, 'store']);
Route::delete('fiscal-years/{fiscalYear}', [FiscalYearController::class, 'destroy'])->whereNumber('fiscalYear');
// Closing a year (V-07, PK-05-P3-11) on periods.lock: the preview writes nothing; the close posts the closing entry.
Route::get('fiscal-years/{fiscalYear}/close-preview', [YearCloseController::class, 'preview'])->whereNumber('fiscalYear');
Route::post('fiscal-years/{fiscalYear}/close', [YearCloseController::class, 'close'])->whereNumber('fiscalYear');

// The periods of S2-04: one year's periods on periods.manage, locked and unlocked in order on periods.lock (V-06). A {period} is read inside the company.
Route::get('periods', [PeriodController::class, 'index']);
Route::post('periods/{period}/lock', [PeriodController::class, 'lock'])->whereNumber('period');
Route::post('periods/{period}/unlock', [PeriodController::class, 'unlock'])->whereNumber('period');

// The journal entries of S2-05 to S2-07 (PK-05): the list and one entry on journal.view, the drafts and the preview on journal.create,
// posting on journal.post and reversing on journal.reverse. A {journalEntry} is read inside the company.
Route::get('journal-entries', [JournalEntryController::class, 'index']);
// The files of S2-05 (the filtered list, Excel) and S2-07 (one entry, PDF), on journal.view (PK-05-P3-07).
Route::get('journal-entries/export', [JournalExportController::class, 'entries'])->middleware(['throttle:pdf-export', 'throttle:excel-export']);
Route::get('journal-entries/{journalEntry}/export', [JournalExportController::class, 'entry'])->whereNumber('journalEntry')->middleware(['throttle:pdf-export', 'throttle:excel-export']);
Route::post('journal-entries/preview', [JournalPreviewController::class, 'preview']);
Route::post('journal-entries', [JournalEntryController::class, 'store']);
Route::get('journal-entries/{journalEntry}', [JournalEntryController::class, 'show'])->whereNumber('journalEntry');
Route::put('journal-entries/{journalEntry}', [JournalEntryController::class, 'update'])->whereNumber('journalEntry');
Route::delete('journal-entries/{journalEntry}', [JournalEntryController::class, 'destroy'])->whereNumber('journalEntry');
Route::post('journal-entries/{journalEntry}/post', [JournalPostController::class, 'post'])->whereNumber('journalEntry');
Route::post('journal-entries/{journalEntry}/reverse', [JournalPostController::class, 'reverse'])->whereNumber('journalEntry');

// The cost centers of S2-08 (PK-05-P3-08): the list and one center on cost-centers.manage and the pickers' abilities,
// the writes on cost-centers.manage. A {costCenter} is read inside the company.
Route::get('cost-centers', [CostCenterController::class, 'index']);
Route::get('cost-centers/{costCenter}', [CostCenterController::class, 'show'])->whereNumber('costCenter');
Route::post('cost-centers', [CostCenterController::class, 'store']);
Route::put('cost-centers/{costCenter}', [CostCenterController::class, 'update'])->whereNumber('costCenter');
Route::post('cost-centers/{costCenter}/deactivate', [CostCenterController::class, 'deactivate'])->whereNumber('costCenter');
Route::post('cost-centers/{costCenter}/activate', [CostCenterController::class, 'activate'])->whereNumber('costCenter');
Route::delete('cost-centers/{costCenter}', [CostCenterController::class, 'destroy'])->whereNumber('costCenter');

// The general ledger of S2-09 (PK-05-P3-10) on reports.view: one page, and the file of every line of the range
// (Excel under excel-export, or the PDF that prints it, under pdf-export).
Route::get('reports/general-ledger', [GeneralLedgerController::class, 'index']);
Route::get('reports/general-ledger/export', [GeneralLedgerController::class, 'export'])->name('reports.general-ledger.export')->middleware(['throttle:pdf-export', 'throttle:excel-export']);

// The taxes of S3-03 (PK-06-P3-02): the list on taxes.manage and the pickers' abilities (screens S3, point 1), the writes
// on taxes.manage. A {tax} is read inside the company.
Route::get('taxes', [TaxController::class, 'index']);
Route::post('taxes', [TaxController::class, 'store']);
Route::put('taxes/{tax}', [TaxController::class, 'update'])->whereNumber('tax');
Route::post('taxes/{tax}/deactivate', [TaxController::class, 'deactivate'])->whereNumber('tax');
Route::post('taxes/{tax}/activate', [TaxController::class, 'activate'])->whereNumber('tax');
Route::delete('taxes/{tax}', [TaxController::class, 'destroy'])->whereNumber('tax');
