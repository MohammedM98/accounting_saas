<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;

use function Pest\Laravel\get;

it('answers 200 on /up', function () {
    get('/up')->assertOk();
});

it('answers 500 on /up when Redis is down', function () {
    config(['app.debug' => false, 'database.redis.default.port' => 1]);
    Redis::purge('default');

    get('/up')->assertStatus(500);
});

it('answers 500 on /up when MySQL is down', function () {
    config(['app.debug' => false, 'database.connections.mysql.port' => 1]);
    DB::purge('mysql');

    get('/up')->assertStatus(500);
});

// The tables built so far, in database section 2's order: PK-00 none, PK-01 tenants, currencies, branches,
// users, sessions and password_reset_tokens; PK-02 roles and permissions; PK-03 tenant_settings, document_sequences and audit_logs;
// PK-04 exchange_rates, fiscal_years, periods and accounts; PK-10 plans and subscriptions; PK-05 cost_centers, journal_entries and journal_lines;
// PK-06 taxes, partners and cash_accounts; PK-07 invoices, invoice_items and attachments; PK-08 vouchers and voucher_allocations.
it('runs migrate:fresh on an empty database', function () {
    expect(Artisan::call('migrate:fresh'))->toBe(0)
        ->and(DB::connection()->getDriverName())->toBe('mysql')
        ->and(Schema::getTableListing(DB::connection()->getDatabaseName(), false))->toBe(['accounts', 'attachments', 'audit_logs', 'branches', 'cash_accounts', 'cost_centers', 'currencies', 'document_sequences', 'exchange_rates', 'fiscal_years', 'invoice_items', 'invoices', 'journal_entries', 'journal_lines', 'migrations', 'partners', 'password_reset_tokens', 'periods', 'permissions', 'plans', 'roles', 'sessions', 'subscriptions', 'taxes', 'tenant_settings', 'tenants', 'users', 'voucher_allocations', 'vouchers']);
});
