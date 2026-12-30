<?php

namespace Tests\Support;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\ExchangeRate;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\Period;
use App\Modules\Accounting\Models\Tax;
use App\Modules\Accounting\Services\FiscalYearService;
use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\DocumentSequence;
use App\Modules\Core\Models\Role;
use App\Modules\Core\Models\TenantSetting;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\LogoService;
use App\Modules\Core\Services\SessionTerminator;
use App\Modules\Core\Services\TwoFactorService;
use App\Modules\Platform\Models\Plan;
use App\Modules\Trade\Models\CashAccount;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Models\InvoiceItem;
use App\Modules\Trade\Models\Partner;
use App\Support\TenantContext;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use LogicException;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\HttpFoundation\Response;

/**
 * R-08 (docs/tests.md section 3): for every route of route:list under /api/v1, but the public list
 * of SB-01 and /api/v1/platform, how company B's owner calls it with company A's ids and what it
 * must answer. R08Test fails on a route with no line here, so a package cannot add a route without
 * its isolation case: each package's P6 step adds its routes.
 *
 * Whatever the line, R08Test also checks that A's rows are unchanged after the call, that the answer
 * holds no email of A and that no user of A was mailed. A route with an id in its path answers 404.
 *
 * @phpstan-type IsolationCase array{expect: 'not_found'|'empty'|'refused'|'own', path: array<string, int|string>, query: array<string, mixed>, body: array<string, mixed>, field?: string, sees?: Closure(TestResponse<Response>): bool}
 */
final class IsolationMap
{
    /**
     * Keyed "METHOD /uri" as route:list prints the route.
     *
     * @return array<string, Closure(TwoCompanies): IsolationCase>
     */
    public static function routes(): array
    {
        return [
            // PK-01: no route takes an id, so each answers B's own data only.
            'POST /api/v1/logout' => fn () => self::own(fn (TestResponse $r) => $r->json() === ['data' => ['signed_out' => true]]),
            'GET /api/v1/me' => fn (TwoCompanies $c) => self::own(fn (TestResponse $r) => $r->json('data.user.id') === $c->b->id
                && $r->json('data.company.id') === $c->b->tenant_id),
            'POST /api/v1/email/verification-notification' => fn () => self::own(fn (TestResponse $r) => $r->json() === ['data' => ['sent' => true]]),
            // PK-02: the four roles are B's own, and their counts count B's users only.
            'GET /api/v1/roles' => fn (TwoCompanies $c) => self::own(fn (TestResponse $r) => array_column((array) $r->json('data'), 'id')
                === app(TenantContext::class)->run((int) $c->b->tenant_id, fn () => Role::query()->orderBy('id')->pluck('id')->all())
                && array_column((array) $r->json('data'), 'users_count') === [1, 0, 0, 0]),
            // PK-02: the users list holds B's owner alone; a user of A is not found, and A's role is no role of B.
            'GET /api/v1/users' => fn (TwoCompanies $c) => self::own(fn (TestResponse $r) => array_column((array) $r->json('data'), 'id') === [$c->b->id]),
            'POST /api/v1/users' => fn (TwoCompanies $c) => self::refused('role_id', ['name' => 'ليلى حداد', 'email' => 'layla@b.test',
                'role_id' => $c->inA(fn () => (int) Role::query()->where('key', 'viewer')->value('id')),
                'password' => 'Layla-Pass-2026', 'password_confirmation' => 'Layla-Pass-2026']),
            'GET /api/v1/users/{user}' => fn (TwoCompanies $c) => self::notFound(['user' => $c->a->id]),
            'PUT /api/v1/users/{user}' => fn (TwoCompanies $c) => self::notFound(['user' => $c->a->id], ['name' => 'B', 'email' => 'owner@a.test']),
            'POST /api/v1/users/{user}/deactivate' => fn (TwoCompanies $c) => self::notFound(['user' => $c->a->id]),
            'POST /api/v1/users/{user}/activate' => fn (TwoCompanies $c) => self::notFound(['user' => $c->a->id]),
            'DELETE /api/v1/users/{user}/two-factor' => fn (TwoCompanies $c) => self::notFound(['user' => $c->a->id]),
            // PK-02: two-factor of B's owner's own account; each line sets up the state its route needs.
            'POST /api/v1/me/two-factor' => fn () => self::own(fn (TestResponse $r) => array_keys((array) $r->json('data')) === ['qr_svg', 'setup_key'],
                ['current_password' => TwoCompanies::PASSWORD]),
            'POST /api/v1/me/two-factor/confirm' => fn (TwoCompanies $c) => self::own(fn (TestResponse $r) => count((array) $r->json('data.recovery_codes')) === 8,
                ['code' => self::codeOf(app(TwoFactorService::class)->start($c->b)['setup_key'])]),
            'POST /api/v1/me/two-factor/recovery-codes' => function (TwoCompanies $c) {
                self::twoFactorOn($c->b);

                return self::own(fn (TestResponse $r) => count((array) $r->json('data.recovery_codes')) === 8, ['current_password' => TwoCompanies::PASSWORD]);
            },
            'DELETE /api/v1/me/two-factor' => function (TwoCompanies $c) {
                self::twoFactorOn($c->b);

                return self::own(fn (TestResponse $r) => $r->json() === ['data' => ['two_factor_enabled' => false]], ['current_password' => TwoCompanies::PASSWORD]);
            },
            // PK-02: the profile, the password and the sessions of B's owner's own account. A has a session
            // row of its own, which B's list never shows and B can neither end by its hash nor with the others.
            'PUT /api/v1/me' => fn (TwoCompanies $c) => self::own(fn (TestResponse $r) => $r->json('data.id') === $c->b->id
                && $r->json('data.name') === 'B', ['name' => 'B']),
            'PUT /api/v1/me/password' => fn () => self::own(fn (TestResponse $r) => $r->json() === ['data' => ['changed' => true]],
                ['current_password' => TwoCompanies::PASSWORD, 'password' => TwoCompanies::PASSWORD, 'password_confirmation' => TwoCompanies::PASSWORD]),
            'GET /api/v1/me/sessions' => function (TwoCompanies $c) {
                self::sessionOf($c->a, 'session-of-a');
                self::sessionOf($c->b, 'session-of-b');

                return self::own(fn (TestResponse $r) => array_column((array) $r->json('data'), 'id') === [SessionTerminator::hash('session-of-b')]);
            },
            'DELETE /api/v1/me/sessions/{id}' => fn (TwoCompanies $c) => self::notFound(['id' => SessionTerminator::hash(self::sessionOf($c->a, 'session-of-a'))]),
            'DELETE /api/v1/me/sessions' => function (TwoCompanies $c) {
                self::sessionOf($c->a, 'session-of-a');

                return self::own(fn (TestResponse $r) => $r->json() === ['data' => ['ended' => true]]);
            },
            // PK-03: the settings take no id; each answers B's own, told apart by B's default branch.
            'GET /api/v1/settings' => fn (TwoCompanies $c) => self::own(fn (TestResponse $r) => $r->json('data.settings.default_branch_id') === $c->b->branch_id),
            'PUT /api/v1/settings' => fn (TwoCompanies $c) => self::own(fn (TestResponse $r) => $r->json('data.settings.default_branch_id') === $c->b->branch_id
                && $r->json('data.settings.company_phone') === '022951234', ['settings' => ['company_phone' => '022951234']]),
            // PK-03: the logo takes no id. B uploads and removes its own; with no logo of its own, B finds none, though A has one.
            'POST /api/v1/settings/logo' => function (TwoCompanies $c) {
                Storage::fake('local');
                $logoOfB = fn () => app(TenantContext::class)->run((int) $c->b->tenant_id, fn () => TenantSetting::valueOf('logo_path'));

                return self::own(fn (TestResponse $r) => $r->json() === ['data' => ['logo_url' => '/api/v1/settings/logo']]
                    && str_starts_with((string) $logoOfB(), "tenants/{$c->b->tenant_id}/"), ['file' => self::png()]);
            },
            'GET /api/v1/settings/logo' => function (TwoCompanies $c) {
                Storage::fake('local');
                self::logoOf($c->a, true);
                self::logoOf($c->b, false);

                return self::notFound([]);
            },
            'DELETE /api/v1/settings/logo' => function (TwoCompanies $c) {
                Storage::fake('local');
                self::logoOf($c->a, true);
                self::logoOf($c->b, true);

                return self::own(fn (TestResponse $r) => $r->json() === ['data' => ['logo_url' => null]]);
            },
            // PK-03: the numbering of the year that contains today (decision 71), B's seven rows only.
            'GET /api/v1/document-sequences' => function (TwoCompanies $c) {
                $year = now('Asia/Hebron')->format('Y');
                $make = fn () => app(FiscalYearService::class)->create(['name' => $year, 'start_date' => "{$year}-01-01", 'end_date' => "{$year}-12-31"]);
                $c->inA($make);
                $ids = app(TenantContext::class)->run((int) $c->b->tenant_id, function () use ($make) {
                    $make();

                    return DocumentSequence::query()->orderBy('id')->pluck('id')->all();
                });

                return self::own(fn (TestResponse $r) => array_column((array) $r->json('data'), 'id') === $ids);
            },
            // PK-03: the branches of S1-11. B lists its own branch only; A's code is free in B; A's branch is not found.
            'GET /api/v1/branches' => fn (TwoCompanies $c) => self::own(fn (TestResponse $r) => array_column((array) $r->json('data'), 'id')
                === app(TenantContext::class)->run((int) $c->b->tenant_id, fn () => Branch::query()->orderBy('code')->pluck('id')->all())),
            'POST /api/v1/branches' => function (TwoCompanies $c) {
                $c->inA(fn () => Branch::factory()->create(['code' => 'RAM']));

                return self::own(fn (TestResponse $r) => $r->json('data.code') === 'RAM'
                    && DB::table('branches')->where('id', $r->json('data.id'))->value('tenant_id') === $c->b->tenant_id, ['code' => 'RAM', 'name' => 'رام الله']);
            },
            'PUT /api/v1/branches/{branch}' => fn (TwoCompanies $c) => self::notFound(['branch' => self::branchOfA($c)], ['code' => 'JNN', 'name' => 'جنين']),
            'POST /api/v1/branches/{branch}/make-default' => fn (TwoCompanies $c) => self::notFound(['branch' => self::branchOfA($c)]),
            'POST /api/v1/branches/{branch}/deactivate' => fn (TwoCompanies $c) => self::notFound(['branch' => self::branchOfA($c)]),
            'POST /api/v1/branches/{branch}/activate' => fn (TwoCompanies $c) => self::notFound(['branch' => self::branchOfA($c, false)]),
            'DELETE /api/v1/branches/{branch}' => fn (TwoCompanies $c) => self::notFound(['branch' => self::branchOfA($c)]),
            // PK-03: the audit log of S1-13. A's rows never show, even filtered by an A record (AuditLogsTest refuses A's user).
            'GET /api/v1/audit-logs' => function (TwoCompanies $c) {
                $range = ['date_from' => now('Asia/Hebron')->subDay()->toDateString(), 'date_to' => now('Asia/Hebron')->addDay()->toDateString()];
                $c->inA(fn () => AuditLog::factory()->create(['auditable_type' => 'users', 'auditable_id' => $c->a->id, 'user_id' => $c->a->id]));

                return self::emptyList(['filter' => $range + ['auditable_type' => 'users', 'auditable_id' => $c->a->id]]);
            },
            // PK-04: the chart of accounts of S2-01. A filter by A's group finds nothing in B; A's account is not found.
            'GET /api/v1/accounts' => fn (TwoCompanies $c) => self::emptyList(['filter' => ['parent_id' => self::accountOfA($c, '1')]]),
            'GET /api/v1/accounts/{account}' => fn (TwoCompanies $c) => self::notFound(['account' => self::accountOfA($c, '1101')]),
            // PK-04: the export of the chart takes no id: B's file holds B's chart and none of A's accounts.
            'GET /api/v1/accounts/export' => function (TwoCompanies $c) {
                $c->inA(fn () => Account::create(['parent_id' => self::accountOfA($c, '11'), 'code' => '1108', 'name_ar' => 'صندوق الشركة أ',
                    'name_en' => 'Cash of A', 'type' => 'asset', 'normal_balance' => 'debit', 'is_group' => false, 'level' => 3]));

                return self::own(function (TestResponse $r) {
                    $names = array_column(self::sheetRows($r->streamedContent()), 1);

                    return in_array('الصندوق الرئيسي', $names, true) && ! in_array('صندوق الشركة أ', $names, true);
                }, ['format' => 'xlsx']);
            },
            // PK-04: the account writes. A's group is no parent in B; A's account is not found.
            'POST /api/v1/accounts' => fn (TwoCompanies $c) => self::refused('parent_id', ['parent_id' => self::accountOfA($c, '11')] + AbilityMap::accountForm('1108')),
            'PUT /api/v1/accounts/{account}' => fn (TwoCompanies $c) => self::notFound(['account' => self::accountOfA($c, '5206')], AbilityMap::accountForm('5206')),
            'POST /api/v1/accounts/{account}/deactivate' => fn (TwoCompanies $c) => self::notFound(['account' => self::accountOfA($c, '5206')]),
            'POST /api/v1/accounts/{account}/activate' => fn (TwoCompanies $c) => self::notFound(['account' => self::accountOfA($c, '5206')]),
            'DELETE /api/v1/accounts/{account}' => fn (TwoCompanies $c) => self::notFound(['account' => self::accountOfA($c, '5206')]),
            // PK-04: the currencies of S2-03. B's list holds B's three currencies, without A's rate of USD; A's EUR does not stop B's.
            'GET /api/v1/currencies' => function (TwoCompanies $c) {
                $c->inA(fn () => ExchangeRate::factory()->create(['currency_id' => self::currencyOfA($c, 'USD'), 'created_by' => $c->a->id]));

                return self::own(fn (TestResponse $r) => array_column((array) $r->json('data'), 'code') === ['ILS', 'JOD', 'USD']
                    && array_column((array) $r->json('data'), 'latest_rate_date') === [null, null, null]
                    && array_column((array) $r->json('data'), 'id') === app(TenantContext::class)->run((int) $c->b->tenant_id,
                        fn () => Currency::query()->orderBy('code')->pluck('id')->all()));
            },
            'POST /api/v1/currencies' => function (TwoCompanies $c) {
                $c->inA(fn () => Currency::factory()->create(['code' => 'EUR']));

                return self::own(fn (TestResponse $r) => $r->json('data.code') === 'EUR'
                    && DB::table('currencies')->where('id', $r->json('data.id'))->value('tenant_id') === $c->b->tenant_id,
                    ['code' => 'EUR', 'name_ar' => 'يورو', 'name_en' => 'Euro', 'symbol' => '€', 'decimal_places' => 2]);
            },
            'PUT /api/v1/currencies/{currency}' => fn (TwoCompanies $c) => self::notFound(['currency' => self::currencyOfA($c, 'USD')],
                ['name_ar' => 'دولار', 'name_en' => 'Dollar', 'symbol' => '$']),
            'POST /api/v1/currencies/{currency}/deactivate' => fn (TwoCompanies $c) => self::notFound(['currency' => self::currencyOfA($c, 'USD')]),
            'POST /api/v1/currencies/{currency}/activate' => function (TwoCompanies $c) {
                $c->inA(fn () => Currency::query()->where('code', 'JOD')->update(['is_active' => false]));

                return self::notFound(['currency' => self::currencyOfA($c, 'JOD')]);
            },
            // PK-04: the exchange rates of S2-03. A's USD is no currency of B: its rates list empty, it takes no rate and gives no latest; A's rate is not found.
            'GET /api/v1/exchange-rates' => function (TwoCompanies $c) {
                self::rateOfA($c);

                return self::emptyList(['filter' => ['currency_id' => self::currencyOfA($c, 'USD')]]);
            },
            'GET /api/v1/exchange-rates/latest' => function (TwoCompanies $c) {
                self::rateOfA($c);

                return self::refused('currency_id', [], ['currency_id' => self::currencyOfA($c, 'USD'), 'date' => '2026-03-10']);
            },
            'POST /api/v1/exchange-rates' => fn (TwoCompanies $c) => self::refused('currency_id',
                ['currency_id' => self::currencyOfA($c, 'USD'), 'rate_date' => '2026-03-10', 'rate' => '3.70']),
            'PUT /api/v1/exchange-rates/{exchangeRate}' => fn (TwoCompanies $c) => self::notFound(['exchangeRate' => self::rateOfA($c)],
                ['rate_date' => '2026-03-02', 'rate' => '3.80']),
            'DELETE /api/v1/exchange-rates/{exchangeRate}' => fn (TwoCompanies $c) => self::notFound(['exchangeRate' => self::rateOfA($c)]),
            // PK-04: the fiscal years of S2-04. B lists and proposes from its own years only; A's year is no overlap and no name taken in B.
            'GET /api/v1/fiscal-years' => function (TwoCompanies $c) {
                self::yearOfA($c);
                $own = app(TenantContext::class)->run((int) $c->b->tenant_id, fn () => FiscalYear::query()->orderByDesc('start_date')->get(['id', 'end_date']));

                return self::own(fn (TestResponse $r) => array_column((array) $r->json('data'), 'id') === $own->pluck('id')->all()
                    && $r->json('meta.next_year.start_date') === ($own->isEmpty() ? now('Asia/Hebron')->format('Y').'-01-01'
                        : $own->first()->end_date->addDay()->toDateString()));
            },
            'POST /api/v1/fiscal-years' => function (TwoCompanies $c) {
                $c->inA(fn () => app(FiscalYearService::class)->create(['name' => '2090', 'start_date' => '2090-01-01', 'end_date' => '2090-12-31']));

                return self::own(fn (TestResponse $r) => $r->json('data.name') === '2090' && count((array) $r->json('data.periods')) === 12
                    && DB::table('fiscal_years')->where('id', $r->json('data.id'))->value('tenant_id') === $c->b->tenant_id,
                    ['name' => '2090', 'start_date' => '2090-01-01', 'end_date' => '2090-12-31']);
            },
            'DELETE /api/v1/fiscal-years/{fiscalYear}' => fn (TwoCompanies $c) => self::notFound(['fiscalYear' => self::yearOfA($c)]),
            // PK-05-P3-11: A's year is not found by B, so B neither previews nor closes it.
            'GET /api/v1/fiscal-years/{fiscalYear}/close-preview' => fn (TwoCompanies $c) => self::notFound(['fiscalYear' => self::yearOfA($c)]),
            'POST /api/v1/fiscal-years/{fiscalYear}/close' => fn (TwoCompanies $c) => self::notFound(['fiscalYear' => self::yearOfA($c)]),
            // PK-04: the periods of S2-04. A's year lists nothing in B; A's January is not found, so locking or unlocking it never moves A's periods.
            'GET /api/v1/periods' => fn (TwoCompanies $c) => self::emptyList(['filter' => ['fiscal_year_id' => self::yearOfA($c)]]),
            'POST /api/v1/periods/{period}/lock' => fn (TwoCompanies $c) => self::notFound(['period' => self::januaryOfA($c)]),
            // A year of A's own with a locked January, so A's shared 2026 stays open for the other lines.
            'POST /api/v1/periods/{period}/unlock' => fn (TwoCompanies $c) => self::notFound(['period' => $c->inA(fn () => Period::factory()
                ->for(FiscalYear::factory()->state(['name' => '2092', 'start_date' => '2092-01-01', 'end_date' => '2092-01-31']))
                ->create(['name' => 'كانون الثاني 2092', 'start_date' => '2092-01-01', 'end_date' => '2092-01-31',
                    'status' => 'locked', 'locked_at' => now(), 'locked_by' => $c->a->id])->id)]),
            // PK-05: A's draft is not found by B, so B neither reads, replaces nor deletes it; A's accounts and currency are no rows of B.
            'GET /api/v1/journal-entries/{journalEntry}' => fn (TwoCompanies $c) => self::notFound(['journalEntry' => self::draftOfA($c)]),
            'PUT /api/v1/journal-entries/{journalEntry}' => fn (TwoCompanies $c) => self::notFound(['journalEntry' => self::draftOfA($c)], AbilityMap::entryForm($c->a)),
            'DELETE /api/v1/journal-entries/{journalEntry}' => fn (TwoCompanies $c) => self::notFound(['journalEntry' => self::draftOfA($c)]),
            'POST /api/v1/journal-entries' => fn (TwoCompanies $c) => self::refused('lines.0.account_id', AbilityMap::entryForm($c->a)),
            // A line naming A's currency is no line B can read: the preview leaves both out and totals nothing.
            'POST /api/v1/journal-entries/preview' => fn (TwoCompanies $c) => self::own(fn (TestResponse $r) => $r->json('data.lines') === []
                && $r->json('data.total_debit') === '0.0000' && $r->json('data.total_credit') === '0.0000', AbilityMap::entryForm($c->a)),
            // PK-07-P3-03: A's draft invoice is not found by B; A's party, currency and account are no rows of B, so the preview reads no line.
            'GET /api/v1/invoices/{invoice}' => fn (TwoCompanies $c) => self::notFound(['invoice' => self::invoiceOfA($c)]),
            'PUT /api/v1/invoices/{invoice}' => fn (TwoCompanies $c) => self::notFound(['invoice' => self::invoiceOfA($c)], AbilityMap::invoiceForm($c->a)),
            'DELETE /api/v1/invoices/{invoice}' => fn (TwoCompanies $c) => self::notFound(['invoice' => self::invoiceOfA($c)]),
            'POST /api/v1/invoices/{invoice}/approve' => fn (TwoCompanies $c) => self::notFound(['invoice' => self::invoiceOfA($c)]),
            'POST /api/v1/invoices' => fn (TwoCompanies $c) => self::refused('partner_id', AbilityMap::invoiceForm($c->a)),
            'POST /api/v1/invoices/preview' => fn (TwoCompanies $c) => self::own(fn (TestResponse $r) => $r->json('data.items') === []
                && $r->json('data.total') === '0.0000' && $r->json('data.partner_balance') === null && $r->json('data.proposed_due_date') === null,
                AbilityMap::invoiceForm($c->a)),
            // PK-07-P3-05: A's party is no filter of B, on the screen and in the file; A's invoice is not printed, alone or among the ticked ones.
            'GET /api/v1/invoices' => fn (TwoCompanies $c) => self::refused('filter.partner_id', [],
                ['filter' => ['type' => 'sales', 'partner_id' => self::partnerOfA($c)]]),
            'GET /api/v1/invoices/export' => fn (TwoCompanies $c) => self::refused('filter.partner_id', [],
                ['format' => 'xlsx', 'filter' => ['type' => 'sales', 'partner_id' => self::partnerOfA($c)]]),
            'GET /api/v1/invoices/print' => fn (TwoCompanies $c) => self::refused('filter.ids', [], ['filter' => ['ids' => [self::invoiceOfA($c)]]]),
            'GET /api/v1/invoices/{invoice}/export' => fn (TwoCompanies $c) => self::notFound(['invoice' => self::invoiceOfA($c)], ['format' => 'pdf']),
            // PK-07-P3-07: A's document takes no file of B and lists none; A's file is not found, to read or to delete.
            'GET /api/v1/attachments' => fn (TwoCompanies $c) => self::notFound([], ['filter' => ['attachable_type' => 'invoices', 'attachable_id' => self::invoiceOfA($c)]]),
            'POST /api/v1/attachments' => function (TwoCompanies $c) {
                Storage::fake('private');

                return self::notFound([], ['attachable_type' => 'invoices', 'attachable_id' => self::invoiceOfA($c), 'file' => self::png()]);
            },
            'GET /api/v1/attachments/{attachment}' => fn (TwoCompanies $c) => self::notFound(['attachment' => AbilityMap::attachmentOf($c->a)]),
            'DELETE /api/v1/attachments/{attachment}' => fn (TwoCompanies $c) => self::notFound(['attachment' => AbilityMap::attachmentOf($c->a)]),
            // PK-05-P3-06: A's account or branch in a filter is no row of B (gate G3); A's entries are not found to post or reverse.
            'GET /api/v1/journal-entries' => fn (TwoCompanies $c) => self::refused('filter.account_id', [], ['filter' => ['account_id' => self::accountOfA($c, '1101')]]),
            'POST /api/v1/journal-entries/{journalEntry}/post' => fn (TwoCompanies $c) => self::notFound(['journalEntry' => AbilityMap::entryOf($c->a, false)]),
            'POST /api/v1/journal-entries/{journalEntry}/reverse' => fn (TwoCompanies $c) => self::notFound(['journalEntry' => AbilityMap::entryOf($c->a, true)],
                ['entry_date' => '2026-03-20', 'description' => 'عكس القيد']),
            // PK-05-P3-07: the list's file takes the list's filters, so A's account is no row of B; A's entry is not found to print.
            'GET /api/v1/journal-entries/export' => fn (TwoCompanies $c) => self::refused('filter.account_id', [],
                ['format' => 'xlsx', 'filter' => ['account_id' => self::accountOfA($c, '1101')]]),
            'GET /api/v1/journal-entries/{journalEntry}/export' => fn (TwoCompanies $c) => self::notFound(['journalEntry' => AbilityMap::entryOf($c->a, true)], ['format' => 'pdf']),
            // PK-05-P3-10: A's account in the general ledger's filter is no row of B (gate G3), on the screen and in the file.
            'GET /api/v1/reports/general-ledger' => fn (TwoCompanies $c) => self::refused('filter.account_id', [],
                ['filter' => ['account_id' => self::accountOfA($c, '1101'), 'date_from' => '2026-03-01', 'date_to' => '2026-03-31']]),
            'GET /api/v1/reports/general-ledger/export' => fn (TwoCompanies $c) => self::refused('filter.account_id', [],
                ['format' => 'xlsx', 'filter' => ['account_id' => self::accountOfA($c, '1101'), 'date_from' => '2026-03-01', 'date_to' => '2026-03-31']]),
            // PK-05-P3-08: the cost centers of S2-08. A's group lists nothing in B and is no parent there; A's center is not found.
            'GET /api/v1/cost-centers' => fn (TwoCompanies $c) => self::emptyList(['filter' => ['parent_id' => self::centerOfA($c)]]),
            'GET /api/v1/cost-centers/{costCenter}' => fn (TwoCompanies $c) => self::notFound(['costCenter' => self::centerOfA($c)]),
            'POST /api/v1/cost-centers' => fn (TwoCompanies $c) => self::refused('parent_id', ['parent_id' => self::centerOfA($c)] + AbilityMap::centerForm('20')),
            'PUT /api/v1/cost-centers/{costCenter}' => fn (TwoCompanies $c) => self::notFound(['costCenter' => self::centerOfA($c)], AbilityMap::centerForm('10')),
            'POST /api/v1/cost-centers/{costCenter}/deactivate' => fn (TwoCompanies $c) => self::notFound(['costCenter' => self::centerOfA($c)]),
            'POST /api/v1/cost-centers/{costCenter}/activate' => fn (TwoCompanies $c) => self::notFound(['costCenter' => self::centerOfA($c)]),
            'DELETE /api/v1/cost-centers/{costCenter}' => fn (TwoCompanies $c) => self::notFound(['costCenter' => self::centerOfA($c)]),
            // PK-06-P3-02: the taxes of S3-03. B's list holds B's own VAT16 only; A's accounts are no accounts of B; A's tax is not found.
            'GET /api/v1/taxes' => fn (TwoCompanies $c) => self::own(fn (TestResponse $r) => array_column((array) $r->json('data'), 'code') === ['VAT16']
                && array_column((array) $r->json('data'), 'id') !== [self::taxOfA($c)]),
            'POST /api/v1/taxes' => fn (TwoCompanies $c) => self::refused('sales_account_id', AbilityMap::taxForm($c->a, 'VAT0')),
            'PUT /api/v1/taxes/{tax}' => fn (TwoCompanies $c) => self::notFound(['tax' => self::taxOfA($c)], AbilityMap::taxForm($c->b, 'VAT16')),
            'POST /api/v1/taxes/{tax}/deactivate' => fn (TwoCompanies $c) => self::notFound(['tax' => self::taxOfA($c)]),
            'POST /api/v1/taxes/{tax}/activate' => fn (TwoCompanies $c) => self::notFound(['tax' => self::taxOfA($c)]),
            'DELETE /api/v1/taxes/{tax}' => fn (TwoCompanies $c) => self::notFound(['tax' => self::taxOfA($c)]),
            // PK-06-P3-03: the parties of S3-01 and S3-02. A's accounts are no accounts of B; A's party is not found.
            'POST /api/v1/partners' => fn (TwoCompanies $c) => self::refused('receivable_account_id',
                AbilityMap::partnerForm('C-001', ['receivable_account_id' => self::accountOfA($c, '1102')])),
            'PUT /api/v1/partners/{partner}' => fn (TwoCompanies $c) => self::notFound(['partner' => self::partnerOfA($c)], AbilityMap::partnerForm('C-001')),
            'POST /api/v1/partners/{partner}/deactivate' => fn (TwoCompanies $c) => self::notFound(['partner' => self::partnerOfA($c)]),
            'POST /api/v1/partners/{partner}/activate' => fn (TwoCompanies $c) => self::notFound(['partner' => self::partnerOfA($c)]),
            'DELETE /api/v1/partners/{partner}' => fn (TwoCompanies $c) => self::notFound(['partner' => self::partnerOfA($c)]),
            // PK-06-P3-04: A's account is no control account filter of B, on the screen and in the file; A's party is not found.
            'GET /api/v1/partners' => fn (TwoCompanies $c) => self::refused('filter.control_account_id', [],
                ['include' => 'balance', 'filter' => ['control_account_id' => self::accountOfA($c, '1102')]]),
            'GET /api/v1/partners/{partner}' => fn (TwoCompanies $c) => self::notFound(['partner' => self::partnerOfA($c)]),
            'GET /api/v1/partners/export' => fn (TwoCompanies $c) => self::refused('filter.control_account_id', [],
                ['format' => 'xlsx', 'filter' => ['control_account_id' => self::accountOfA($c, '1102')]]),
            // PK-06-P3-05: the cash accounts of S3-04. A's currency is no filter of B and A's ledger no account of B; A's cash account is not found.
            'GET /api/v1/cash-accounts' => fn (TwoCompanies $c) => self::refused('filter.currency_id', [],
                ['include' => 'balance', 'filter' => ['currency_id' => self::currencyOfA($c, 'USD')]]),
            'POST /api/v1/cash-accounts' => fn (TwoCompanies $c) => self::refused('account_id',
                ['account_id' => self::accountOfA($c, '1101')] + AbilityMap::cashAccountForm($c->b)),
            'PUT /api/v1/cash-accounts/{cashAccount}' => fn (TwoCompanies $c) => self::notFound(['cashAccount' => self::cashAccountOfA($c)], ['name' => 'صندوق']),
            'POST /api/v1/cash-accounts/{cashAccount}/deactivate' => fn (TwoCompanies $c) => self::notFound(['cashAccount' => self::cashAccountOfA($c)]),
            'POST /api/v1/cash-accounts/{cashAccount}/activate' => fn (TwoCompanies $c) => self::notFound(['cashAccount' => self::cashAccountOfA($c)]),
            'DELETE /api/v1/cash-accounts/{cashAccount}' => fn (TwoCompanies $c) => self::notFound(['cashAccount' => self::cashAccountOfA($c)]),
            // PK-10: the subscription page takes no id. A pays, so A has an earlier row and an active one; B sees its own trial and no history.
            'GET /api/v1/subscription' => function (TwoCompanies $c) {
                Subscriptions::onPlan($c->a, Plan::factory()->create(['max_users' => null, 'max_branches' => null]));

                return self::own(fn (TestResponse $r) => $r->json('data.current.status') === 'trial' && $r->json('data.history') === []);
            },
            // PK-10: the renewal request names B's company in the email, never A (R08Test also checks no user of A is mailed).
            'POST /api/v1/subscription/renewal-request' => fn (TwoCompanies $c) => self::own(fn (TestResponse $r) => $r->json() === ['data' => ['sent' => true]],
                ['plan_id' => Plan::query()->where('code', 'starter')->value('id'), 'billing_cycle' => 'monthly']),
        ];
    }

    /**
     * The rows of the first sheet of an Excel file, each a list of its cell values.
     *
     * @return list<list<mixed>>
     */
    private static function sheetRows(string $xlsx): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($path, $xlsx);
        try {
            $reader = new XlsxReader;
            $reader->open($path);
            $rows = [];
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $rows[] = array_values($row->toArray());
                }
                break;
            }
            $reader->close();

            return $rows;
        } finally {
            unlink($path);
        }
    }

    /** The id of company A's seeded account $code. */
    private static function accountOfA(TwoCompanies $c, string $code): int
    {
        return $c->inA(fn () => (int) Account::query()->where('code', $code)->value('id'));
    }

    /** The id of company A's seeded currency $code. */
    private static function currencyOfA(TwoCompanies $c, string $code): int
    {
        return $c->inA(fn () => (int) Currency::query()->where('code', $code)->value('id'));
    }

    /** Company A's rate of its USD on 01/03/2026, made once; its id. */
    private static function rateOfA(TwoCompanies $c): int
    {
        return $c->inA(fn () => ExchangeRate::query()->firstOrCreate(['currency_id' => self::currencyOfA($c, 'USD'), 'rate_date' => '2026-03-01'],
            ['rate' => '3.70', 'created_by' => $c->a->id])->id);
    }

    /** Company A's year 2026 with its periods and sequences, made once; its id. */
    private static function yearOfA(TwoCompanies $c): int
    {
        return $c->inA(fn () => FiscalYear::query()->where('name', '2026')->value('id')
            ?? app(FiscalYearService::class)->create(['name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31'])->id);
    }

    /** The January of company A's year 2026; its id. */
    private static function januaryOfA(TwoCompanies $c): int
    {
        $year = self::yearOfA($c);

        return (int) $c->inA(fn () => Period::query()->where('fiscal_year_id', $year)->where('number', 1)->value('id'));
    }

    /** A new draft of company A with one line, written by A's owner, in A's year 2026; its id. */
    private static function draftOfA(TwoCompanies $c): int
    {
        self::yearOfA($c);

        return $c->inA(fn () => JournalEntry::factory()->hasLines(1, ['account_id' => self::accountOfA($c, '1101'), 'currency_id' => self::currencyOfA($c, 'ILS')])
            ->create(['created_by' => $c->a->id])->id);
    }

    /** A new sales draft of company A with one line, written by A's owner; its id. */
    private static function invoiceOfA(TwoCompanies $c): int
    {
        return $c->inA(function () use ($c): int {
            $invoice = Invoice::factory()->create(['created_by' => $c->a->id]);
            InvoiceItem::factory()->for($invoice)->create();

            return $invoice->id;
        });
    }

    /** Company A's customer C-001, made once; its id. */
    private static function partnerOfA(TwoCompanies $c): int
    {
        return $c->inA(fn (): int => Partner::query()->where('code', 'C-001')->value('id') ?? Partner::factory()->create(['code' => 'C-001'])->id);
    }

    /** Company A's first cash account, made on a new ledger when it has none; its id. */
    private static function cashAccountOfA(TwoCompanies $c): int
    {
        return $c->inA(fn (): int => CashAccount::query()->value('id') ?? CashAccount::factory()->create()->id);
    }

    /** Company A's seeded VAT16; its id. */
    private static function taxOfA(TwoCompanies $c): int
    {
        return (int) $c->inA(fn () => Tax::query()->where('code', 'VAT16')->value('id'));
    }

    /** Company A's group center 10 with its final child 11, made once; the group's id. */
    private static function centerOfA(TwoCompanies $c): int
    {
        return $c->inA(function (): int {
            $group = CostCenter::query()->firstOrCreate(['code' => '10'], ['name' => 'الإدارة', 'is_group' => true]);
            CostCenter::query()->firstOrCreate(['code' => '11'], ['parent_id' => $group->id, 'name' => 'فرع رام الله']);

            return $group->id;
        });
    }

    /** A new branch of company A that nothing points at, switched on or off; its id. */
    private static function branchOfA(TwoCompanies $c, bool $active = true): int
    {
        return $c->inA(fn () => Branch::factory()->create(['is_active' => $active])->id);
    }

    /** A 1×1 PNG upload, a real image. */
    public static function png(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('logo.png', (string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    }

    /** Gives $user's company a logo, or none, whatever an earlier line left; the line fakes the private disk first. */
    public static function logoOf(User $user, bool $has): void
    {
        app(TenantContext::class)->run((int) $user->tenant_id, fn () => $has ? app(LogoService::class)->store(self::png()) : app(LogoService::class)->delete());
    }

    /** Turns two-factor on for $user, whatever an earlier line left. */
    public static function twoFactorOn(User $user): void
    {
        app(TenantContext::class)->run((int) $user->tenant_id, fn () => User::query()->findOrFail($user->id)->forceFill([
            'two_factor_secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP', 'two_factor_recovery_codes' => json_encode(['k3v9q-7xw2m']),
            'two_factor_confirmed_at' => now()])->save());
    }

    /** A row of `sessions` for $user with the session id $id, written once whatever an earlier line left. */
    public static function sessionOf(User $user, string $id): string
    {
        DB::table('sessions')->insertOrIgnore(['id' => $id, 'user_id' => $user->id, 'ip_address' => '10.0.0.1',
            'user_agent' => null, 'payload' => '', 'last_activity' => now()->getTimestamp()]);

        return $id;
    }

    /** The code an authenticator app with $secret shows now. */
    public static function codeOf(string $secret): string
    {
        return app(Google2FA::class)->oathTotp($secret, intdiv(now()->getTimestamp(), 30));
    }

    /**
     * A route with A's ids in its path (and body): 404 not_found.
     *
     * @param  array<string, int|string>  $path
     * @param  array<string, mixed>  $body
     * @return IsolationCase
     */
    public static function notFound(array $path, array $body = []): array
    {
        return ['expect' => 'not_found', 'path' => $path, 'query' => [], 'body' => $body];
    }

    /**
     * A list filtered by A's ids: 200 with an empty data.
     *
     * @param  array<string, mixed>  $query
     * @return IsolationCase
     */
    public static function emptyList(array $query): array
    {
        return ['expect' => 'empty', 'path' => [], 'query' => $query, 'body' => []];
    }

    /**
     * A write or a filter naming A's id in $field: 422 validation_failed on that field (the scoped exists rule).
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $query
     * @return IsolationCase
     */
    public static function refused(string $field, array $body, array $query = []): array
    {
        if (data_get($body + $query, $field) === null) {
            throw new LogicException("A refused line sends A's id in {$field}, which its body and query do not hold.");
        }

        return ['expect' => 'refused', 'path' => [], 'query' => $query, 'body' => $body, 'field' => $field];
    }

    /**
     * A route that takes no id: it answers with success, about B only. The two companies hold the
     * same data, so only ids tell them apart: $sees checks the answer is exactly B's (its ids, or
     * its whole body).
     *
     * @param  Closure(TestResponse<Response>): bool  $sees
     * @param  array<string, mixed>  $body
     * @return IsolationCase
     */
    public static function own(Closure $sees, array $body = []): array
    {
        return ['expect' => 'own', 'path' => [], 'query' => [], 'body' => $body, 'sees' => $sees];
    }
}
