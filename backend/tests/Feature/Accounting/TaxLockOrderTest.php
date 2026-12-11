<?php

namespace Tests\Feature\Accounting\TaxLockOrder;

use App\Modules\Accounting\Models\Tax;
use App\Modules\Core\Services\RegistrationService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Tests\Support\StarterPlan;

/*
| PK-06-FX-01: a tax save keeps decision 94's lock order, the company's tenants row first, so it never
| deadlocks with AccountService, which holds the tenants row FOR UPDATE and then locks an account.
| The race runs a real PHP process (accounting:probe) that must see committed rows, so this file
| truncates instead of using RefreshDatabase's transaction, and empties the tables after each test.
*/

uses(DatabaseTruncation::class);

beforeEach(function () {
    Notification::fake();
    StarterPlan::restore(); // DatabaseTruncation emptied plans too (decision 96)
});

afterEach(function () {
    app(TenantContext::class)->clear();
    Schema::withoutForeignKeyConstraints(function () {
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            if ($table !== 'migrations') {
                DB::table($table)->truncate();
            }
        }
    });
    StarterPlan::restore(); // every database has the registration plan (decision 96)
});

it('a tax saved while an account edit holds the company row waits for it and both commit', function () {
    $owner = app(RegistrationService::class)->register(['name' => 'شركة النور للتجارة', 'base_currency_code' => 'ILS'],
        ['name' => 'سامي خليل', 'email' => 'owner@nour.test', 'password' => 'nour2026pass']);
    Auth::forgetGuards();
    $tenant = (int) $owner->tenant_id; // set by registration
    $sales = app(TenantContext::class)->run($tenant, fn () => Tax::query()->orderBy('id')->firstOrFail()->sales_account_id);

    // This connection does what AccountService::update does: the company's row FOR UPDATE, then the
    // account FOR UPDATE, 500 ms after a probe starts saving a tax on that account. A save that read
    // the account first would hold it shared while waiting for the company row: a deadlock MySQL
    // breaks by rolling one side back. Under decision 94 the save waits on the company row, holding nothing.
    $startAt = (int) (microtime(true) * 1000) + 3000; // milliseconds
    $probe = Process::path(base_path())->timeout(60)->env(['DB_DATABASE' => DB::connection()->getDatabaseName()])->start([
        PHP_BINARY, 'artisan', 'accounting:probe', 'create-tax', (string) $tenant, 'VAT0', "--start-at={$startAt}",
    ]);
    try {
        DB::transaction(function () use ($tenant, $sales, $startAt) {
            DB::table('tenants')->where('id', $tenant)->lockForUpdate()->first(['id']);
            usleep(max(0, $startAt + 500 - (int) (microtime(true) * 1000)) * 1000);
            DB::table('accounts')->where('id', $sales)->lockForUpdate()->first(['id']);
        });
    } finally {
        $result = $probe->wait(); // never leave the probe running into the next test
    }

    expect($result->successful())->toBeTrue($result->errorOutput().$result->output())
        ->and($result->output())->toStartWith('taxed ')
        ->and((int) explode(' ', trim($result->output()))[2])->toBeGreaterThanOrEqual(400) // it waited for the company row
        ->and(app(TenantContext::class)->run($tenant, fn () => Tax::query()->where('code', 'VAT0')->count()))->toBe(1);
});
