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
use App\Modules\Accounting\Policies\ExchangeRatePolicy;
use App\Modules\Accounting\Services\FiscalYearService;
use App\Modules\Accounting\Services\PostingService;
use App\Modules\Core\Abilities;
use App\Modules\Core\Models\Attachment;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Role;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\SessionTerminator;
use App\Modules\Core\Services\TwoFactorService;
use App\Modules\Platform\Models\Plan;
use App\Modules\Trade\Models\CashAccount;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Models\Partner;
use App\Support\TenantContext;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * SB-02 (docs/rules.md): for every route of route:list under /api/v1, but the public list of SB-01
 * and /api/v1/platform, the abilities of conventions C5 that let a user call it, and a call that
 * succeeds for a user who holds one. AuthorizationTest calls each route as a user of each of the four
 * roles: a role holding one of the abilities in config/abilities.php gets success, any other role 403
 * forbidden. It fails on a route with no line here, so a package cannot add a route without its
 * ability: each package's P6 step adds its routes.
 *
 * The abilities of a line are those its policy method accepts (any of them). A route of the
 * signed-in user's own account (OWN_ROUTES) needs no ability: its line
 * is signedIn() and every role succeeds.
 *
 * @phpstan-type AbilityCase array{abilities: list<string>, path: array<string, int|string>, body: array<string, mixed>, sees?: Closure(TestResponse<Response>, string): bool}
 */
final class AbilityMap
{
    /** The abilities, besides cost-centers.manage, of the screens whose pickers and filters read cost centers (screens S2, point 1). */
    private const CENTER_PICKERS = ['journal.create', 'invoices.create', 'vouchers.create', 'reports.view'];

    /** The abilities, besides taxes.manage, of the screens whose pickers and filters read taxes (screens S3, point 1). */
    private const TAX_PICKERS = ['invoices.create', 'settings.manage', 'reports.view'];

    /** The abilities, besides cash-accounts.manage, of the voucher and cheque pickers and filters that list cash accounts (screens S3-04 part 5). */
    private const CASH_PICKERS = ['vouchers.create', 'cheques.manage', 'vouchers.view', 'cheques.view'];

    /** The abilities of a route that needs only a session. */
    public const SIGNED_IN = [];

    /**
     * The signed-in user's own routes ("METHOD /uri", fnmatch): they need a session, not an ability.
     * tests/Arch/PolicyTest.php lets their controller methods skip authorize, and only they may be
     * signedIn() here.
     */
    public const OWN_ROUTES = [
        'POST /api/v1/logout',
        '* /api/v1/me',
        '* /api/v1/me/*',
        'POST /api/v1/email/verification-notification',
    ];

    /**
     * Keyed "METHOD /uri" as route:list prints the route. Each line is called with the calling user
     * and another user of the same company (a viewer) that the user routes act on, and sets up the
     * state its call needs.
     *
     * @return array<string, Closure(User, User): AbilityCase>
     */
    public static function routes(): array
    {
        return [
            // PK-01: the signed-in user's own account.
            'POST /api/v1/logout' => fn () => self::signedIn(),
            'GET /api/v1/me' => fn () => self::signedIn(),
            'POST /api/v1/email/verification-notification' => fn () => self::signedIn(),
            // PK-02: the roles are read by S1-10 (roles.view) and by the user form (users.manage).
            'GET /api/v1/roles' => fn () => self::needs(['roles.view', 'users.manage']),
            // PK-02: the users list is the owner's, and the accountant reads names for the user filter of S1-13.
            'GET /api/v1/users' => fn () => self::needs(['users.manage', 'audit.view'], sees: fn (TestResponse $r, string $role) => $role !== 'accountant'
                || array_filter((array) $r->json('data'), fn (array $row) => array_keys($row) !== ['id', 'name']) === []),
            // PK-10: the company has five users before this call; a plan limit below six seats would answer 409 here.
            'POST /api/v1/users' => fn (User $caller) => self::needs(['users.manage'], body: ['name' => 'ليلى حداد', 'email' => 'layla@nour.test',
                'role_id' => self::roleOf($caller, 'viewer'), 'password' => 'Layla-Pass-2026', 'password_confirmation' => 'Layla-Pass-2026']),
            'GET /api/v1/users/{user}' => fn (User $caller, User $target) => self::needs(['users.manage'], ['user' => $target->id]),
            'PUT /api/v1/users/{user}' => fn (User $caller, User $target) => self::needs(['users.manage'], ['user' => $target->id],
                ['name' => 'هالة يوسف', 'email' => $target->email, 'role_id' => self::roleOf($caller, 'viewer')]),
            'POST /api/v1/users/{user}/deactivate' => fn (User $caller, User $target) => self::needs(['users.manage'], ['user' => self::active($target, true)]),
            'POST /api/v1/users/{user}/activate' => fn (User $caller, User $target) => self::needs(['users.manage'], ['user' => self::active($target, false)]),
            'DELETE /api/v1/users/{user}/two-factor' => function (User $caller, User $target) {
                IsolationMap::twoFactorOn($target);

                return self::needs(['users.manage'], ['user' => $target->id]);
            },
            // PK-02: two-factor of the caller's own account; each line sets up the state its route needs.
            'POST /api/v1/me/two-factor' => function (User $caller) {
                self::twoFactorOff($caller);

                return self::signedIn(body: ['current_password' => TwoCompanies::PASSWORD]);
            },
            'POST /api/v1/me/two-factor/confirm' => function (User $caller) {
                self::twoFactorOff($caller);

                return self::signedIn(body: ['code' => IsolationMap::codeOf(app(TwoFactorService::class)->start($caller)['setup_key'])]);
            },
            'POST /api/v1/me/two-factor/recovery-codes' => function (User $caller) {
                IsolationMap::twoFactorOn($caller);

                return self::signedIn(body: ['current_password' => TwoCompanies::PASSWORD]);
            },
            'DELETE /api/v1/me/two-factor' => function (User $caller) {
                IsolationMap::twoFactorOn($caller);

                return self::signedIn(body: ['current_password' => TwoCompanies::PASSWORD]);
            },
            // PK-02: the profile, the password and the sessions of the caller's own account.
            'PUT /api/v1/me' => fn () => self::signedIn(body: ['name' => 'سامي خليل']),
            'PUT /api/v1/me/password' => fn () => self::signedIn(body: ['current_password' => TwoCompanies::PASSWORD,
                'password' => TwoCompanies::PASSWORD, 'password_confirmation' => TwoCompanies::PASSWORD]),
            'GET /api/v1/me/sessions' => fn () => self::signedIn(),
            'DELETE /api/v1/me/sessions/{id}' => fn (User $caller) => self::signedIn(['id' => SessionTerminator::hash(IsolationMap::sessionOf($caller, "session-of-{$caller->id}"))]),
            'DELETE /api/v1/me/sessions' => fn () => self::signedIn(),
            // PK-03: the company settings of S1-12 are the owner's (decision 45: the header is read from /me).
            'GET /api/v1/settings' => fn () => self::needs(['settings.manage']),
            'PUT /api/v1/settings' => fn () => self::needs(['settings.manage'], body: ['settings' => ['company_phone' => '022951234']]),
            // PK-03: the logo is changed by the owner and read by every user of the company (decision 45); the files go to a fake disk.
            'POST /api/v1/settings/logo' => function () {
                Storage::fake('local');

                return self::needs(['settings.manage'], body: ['file' => IsolationMap::png()]);
            },
            'GET /api/v1/settings/logo' => function (User $caller) {
                Storage::fake('local');
                IsolationMap::logoOf($caller, true);

                return self::companyUser();
            },
            'DELETE /api/v1/settings/logo' => function (User $caller) {
                Storage::fake('local');
                IsolationMap::logoOf($caller, true);

                return self::needs(['settings.manage']);
            },
            // PK-03: the numbering tab of S1-12, read-only.
            'GET /api/v1/document-sequences' => fn () => self::needs(['settings.manage']),
            // PK-03: the branches of S1-11 are read by every user of the company (the switch of S1-06) and written by the owner.
            'GET /api/v1/branches' => fn () => self::companyUser(),
            'POST /api/v1/branches' => fn (User $caller) => self::needs(['branches.manage'], body: ['code' => "N{$caller->id}", 'name' => 'نابلس']),
            'PUT /api/v1/branches/{branch}' => fn (User $caller) => self::needs(['branches.manage'], ['branch' => self::branchOf($caller, true)],
                ['code' => "J{$caller->id}", 'name' => 'جنين']),
            'POST /api/v1/branches/{branch}/make-default' => fn (User $caller) => self::needs(['branches.manage'], ['branch' => self::branchOf($caller, true)]),
            'POST /api/v1/branches/{branch}/deactivate' => fn (User $caller) => self::needs(['branches.manage'], ['branch' => self::branchOf($caller, true)]),
            'POST /api/v1/branches/{branch}/activate' => fn (User $caller) => self::needs(['branches.manage'], ['branch' => self::branchOf($caller, false)]),
            'DELETE /api/v1/branches/{branch}' => fn (User $caller) => self::needs(['branches.manage'], ['branch' => self::branchOf($caller, true)]),
            // PK-03: the audit log of S1-13, read by the owner and the accountant; its range is required (decision 73).
            'GET /api/v1/audit-logs' => fn () => self::needs(['audit.view'], body: ['filter' => ['date_from' => now('Asia/Hebron')->subDays(6)->toDateString(),
                'date_to' => now('Asia/Hebron')->toDateString()]]),
            // PK-04: the chart of S2-01 is read by accounts.view and by the pickers of other screens (screens S2, point 1); one account by accounts.view.
            'GET /api/v1/accounts' => fn () => self::needs(['accounts.view', 'journal.create', 'invoices.create', 'vouchers.create',
                'partners.manage', 'taxes.manage', 'cash-accounts.manage', 'reports.view']),
            'GET /api/v1/accounts/{account}' => fn (User $caller) => self::needs(['accounts.view'],
                ['account' => app(TenantContext::class)->run((int) $caller->tenant_id, fn () => (int) Account::query()->where('code', '1101')->value('id'))]),
            // PK-04: the export of S2-01, a file of the whole chart, on accounts.view (screens S2, point 2).
            'GET /api/v1/accounts/export' => fn () => self::needs(['accounts.view'], body: ['format' => 'xlsx']),
            // PK-04: the account writes of S2-01 and S2-02, on accounts.manage; each acts on a new account nothing points at.
            'POST /api/v1/accounts' => fn (User $caller) => self::needs(['accounts.manage'], body: self::accountForm("N{$caller->id}")),
            'PUT /api/v1/accounts/{account}' => fn (User $caller) => self::needs(['accounts.manage'], ['account' => self::accountOf($caller, true)],
                self::accountForm("E{$caller->id}")),
            'POST /api/v1/accounts/{account}/deactivate' => fn (User $caller) => self::needs(['accounts.manage'], ['account' => self::accountOf($caller, true)]),
            'POST /api/v1/accounts/{account}/activate' => fn (User $caller) => self::needs(['accounts.manage'], ['account' => self::accountOf($caller, false)]),
            'DELETE /api/v1/accounts/{account}' => fn (User $caller) => self::needs(['accounts.manage'], ['account' => self::accountOf($caller, true)]),
            // PK-04: the currencies of S2-03 are read by every user of the company (every document form picks one) and written on currencies.manage.
            'GET /api/v1/currencies' => fn () => self::companyUser(),
            'POST /api/v1/currencies' => fn (User $caller) => self::needs(['currencies.manage'], body: ['code' => 'Y'.chr(65 + intdiv($caller->id, 26) % 26).chr(65 + $caller->id % 26),
                'name_ar' => 'عملة', 'name_en' => 'Currency', 'symbol' => '¤', 'decimal_places' => 2]),
            'PUT /api/v1/currencies/{currency}' => fn (User $caller) => self::needs(['currencies.manage'], ['currency' => self::currencyOf($caller, true)],
                ['name_ar' => 'يورو', 'name_en' => 'Euro', 'symbol' => '€']),
            'POST /api/v1/currencies/{currency}/deactivate' => fn (User $caller) => self::needs(['currencies.manage'], ['currency' => self::currencyOf($caller, true)]),
            'POST /api/v1/currencies/{currency}/activate' => fn (User $caller) => self::needs(['currencies.manage'], ['currency' => self::currencyOf($caller, false)]),
            // PK-04: the exchange rates of S2-03 on currencies.manage; the latest rate also for the document forms (journal, invoices, vouchers).
            'GET /api/v1/exchange-rates' => fn (User $caller) => self::needs(['currencies.manage'], body: ['filter' => ['currency_id' => self::currencyOf($caller, true)]]),
            'GET /api/v1/exchange-rates/latest' => fn (User $caller) => self::needs(['currencies.manage', ...ExchangeRatePolicy::DOCUMENTS],
                body: ['currency_id' => self::rateOf($caller)->currency_id, 'date' => '2026-03-10']),
            'POST /api/v1/exchange-rates' => fn (User $caller) => self::needs(['currencies.manage'],
                body: ['currency_id' => self::currencyOf($caller, true), 'rate_date' => '2026-03-10', 'rate' => '3.70']),
            'PUT /api/v1/exchange-rates/{exchangeRate}' => fn (User $caller) => self::needs(['currencies.manage'], ['exchangeRate' => self::rateOf($caller)->id],
                ['rate_date' => '2026-03-02', 'rate' => '3.80']),
            'DELETE /api/v1/exchange-rates/{exchangeRate}' => fn (User $caller) => self::needs(['currencies.manage'], ['exchangeRate' => self::rateOf($caller)->id]),
            // PK-04: the fiscal years of S2-04 are listed by every user of the company (the year switch) and written on periods.manage.
            'GET /api/v1/fiscal-years' => fn () => self::companyUser(),
            'POST /api/v1/fiscal-years' => fn (User $caller) => self::needs(['periods.manage'], body: ['name' => (string) (3000 + $caller->id),
                'start_date' => (3000 + $caller->id).'-01-01', 'end_date' => (3000 + $caller->id).'-12-31']),
            'DELETE /api/v1/fiscal-years/{fiscalYear}' => fn (User $caller) => self::needs(['periods.manage'], ['fiscalYear' => self::yearOf($caller)]),
            // PK-05-P3-11: the close preview and the close of a year on periods.lock; each caller closes a one-month year of its own,
            // its only period locked and every earlier open year of its company closed first (V-07).
            'GET /api/v1/fiscal-years/{fiscalYear}/close-preview' => fn (User $caller) => self::needs(['periods.lock'], ['fiscalYear' => self::januaryOf($caller, 9000, false)->fiscal_year_id]),
            'POST /api/v1/fiscal-years/{fiscalYear}/close' => fn (User $caller) => self::needs(['periods.lock'], ['fiscalYear' => self::closableYearOf($caller)],
                sees: fn (TestResponse $r) => $r->json('data.status') === 'closed'),
            // PK-04: the periods of S2-04 are listed on periods.manage (and read on reports.view for S2-09's "هذه الفترة", PK-05-P3-10)
            // and locked or unlocked on periods.lock, each caller on a year of its own.
            'GET /api/v1/periods' => fn (User $caller) => self::needs(['periods.manage', 'reports.view'],
                body: ['filter' => ['fiscal_year_id' => self::januaryOf($caller, 6000, false)->fiscal_year_id]]),
            'POST /api/v1/periods/{period}/lock' => fn (User $caller) => self::needs(['periods.lock'], ['period' => self::januaryOf($caller, 7000, false)->id]),
            'POST /api/v1/periods/{period}/unlock' => fn (User $caller) => self::needs(['periods.lock'], ['period' => self::januaryOf($caller, 8000, true)->id]),
            // PK-05: one journal entry of S2-06 and S2-07 on journal.view; the drafts and the preview on journal.create, each write on a new draft of the caller's.
            'GET /api/v1/journal-entries/{journalEntry}' => fn (User $caller) => self::needs(['journal.view'], ['journalEntry' => self::draftOf($caller)]),
            'POST /api/v1/journal-entries' => fn (User $caller) => self::needs(['journal.create'], body: self::entryForm($caller)),
            'PUT /api/v1/journal-entries/{journalEntry}' => fn (User $caller) => self::needs(['journal.create'], ['journalEntry' => self::draftOf($caller)], self::entryForm($caller)),
            'DELETE /api/v1/journal-entries/{journalEntry}' => fn (User $caller) => self::needs(['journal.create'], ['journalEntry' => self::draftOf($caller)]),
            'POST /api/v1/journal-entries/preview' => fn (User $caller) => self::needs(['journal.create'], body: self::entryForm($caller)),
            // PK-05-P3-06: the list on journal.view; posting a balanced draft of the caller's on journal.post, reversing a posted entry of the caller's on journal.reverse.
            'GET /api/v1/journal-entries' => fn () => self::needs(['journal.view']),
            'POST /api/v1/journal-entries/{journalEntry}/post' => fn (User $caller) => self::needs(['journal.post'], ['journalEntry' => self::entryOf($caller, false)]),
            'POST /api/v1/journal-entries/{journalEntry}/reverse' => fn (User $caller) => self::needs(['journal.reverse'], ['journalEntry' => self::entryOf($caller, true)],
                ['entry_date' => '2026-03-20', 'description' => 'عكس القيد']),
            // PK-05-P3-07: the list's Excel file and one entry's PDF on journal.view.
            'GET /api/v1/journal-entries/export' => fn () => self::needs(['journal.view'], body: ['format' => 'xlsx']),
            'GET /api/v1/journal-entries/{journalEntry}/export' => fn (User $caller) => self::needs(['journal.view'], ['journalEntry' => self::draftOf($caller)], ['format' => 'pdf']),
            // PK-05-P3-10: the general ledger of S2-09 and its file on reports.view, on a new account of the caller's.
            'GET /api/v1/reports/general-ledger' => fn (User $caller) => self::needs(['reports.view'], body: self::ledgerQuery($caller)),
            'GET /api/v1/reports/general-ledger/export' => fn (User $caller) => self::needs(['reports.view'], body: ['format' => 'xlsx'] + self::ledgerQuery($caller)),
            // PK-05-P3-08: the cost centers of S2-08, listed and read one by one by cost-centers.manage and the pickers (screens S2, point 1),
            // written on cost-centers.manage; each write acts on a new center of the caller's that nothing points at.
            'GET /api/v1/cost-centers' => fn () => self::needs(['cost-centers.manage', ...self::CENTER_PICKERS]),
            'GET /api/v1/cost-centers/{costCenter}' => fn (User $caller) => self::needs(['cost-centers.manage', ...self::CENTER_PICKERS], ['costCenter' => self::centerOf($caller, true)]),
            'POST /api/v1/cost-centers' => fn (User $caller) => self::needs(['cost-centers.manage'], body: self::centerForm("N{$caller->id}")),
            'PUT /api/v1/cost-centers/{costCenter}' => fn (User $caller) => self::needs(['cost-centers.manage'], ['costCenter' => self::centerOf($caller, true)],
                self::centerForm("E{$caller->id}")),
            'POST /api/v1/cost-centers/{costCenter}/deactivate' => fn (User $caller) => self::needs(['cost-centers.manage'], ['costCenter' => self::centerOf($caller, true)]),
            'POST /api/v1/cost-centers/{costCenter}/activate' => fn (User $caller) => self::needs(['cost-centers.manage'], ['costCenter' => self::centerOf($caller, false)]),
            'DELETE /api/v1/cost-centers/{costCenter}' => fn (User $caller) => self::needs(['cost-centers.manage'], ['costCenter' => self::centerOf($caller, true)]),
            // PK-06-P3-02: the taxes of S3-03, listed by taxes.manage and the pickers (screens S3, point 1), written on taxes.manage;
            // each write acts on a new tax of the caller's that is no default and that nothing points at.
            'GET /api/v1/taxes' => fn () => self::needs(['taxes.manage', ...self::TAX_PICKERS]),
            'POST /api/v1/taxes' => fn (User $caller) => self::needs(['taxes.manage'], body: self::taxForm($caller, "N{$caller->id}")),
            'PUT /api/v1/taxes/{tax}' => fn (User $caller) => self::needs(['taxes.manage'], ['tax' => self::taxOf($caller, true)], self::taxForm($caller, "E{$caller->id}")),
            'POST /api/v1/taxes/{tax}/deactivate' => fn (User $caller) => self::needs(['taxes.manage'], ['tax' => self::taxOf($caller, true)]),
            'POST /api/v1/taxes/{tax}/activate' => fn (User $caller) => self::needs(['taxes.manage'], ['tax' => self::taxOf($caller, false)]),
            'DELETE /api/v1/taxes/{tax}' => fn (User $caller) => self::needs(['taxes.manage'], ['tax' => self::taxOf($caller, true)]),
            // PK-06-P3-03: the parties of S3-01 and S3-02, written on partners.manage; each write acts on a new party of the
            // caller's that nothing points at.
            'POST /api/v1/partners' => fn (User $caller) => self::needs(['partners.manage'], body: self::partnerForm("N{$caller->id}")),
            'PUT /api/v1/partners/{partner}' => fn (User $caller) => self::needs(['partners.manage'], ['partner' => self::partnerOf($caller, true)],
                self::partnerForm("E{$caller->id}")),
            'POST /api/v1/partners/{partner}/deactivate' => fn (User $caller) => self::needs(['partners.manage'], ['partner' => self::partnerOf($caller, true)]),
            'POST /api/v1/partners/{partner}/activate' => fn (User $caller) => self::needs(['partners.manage'], ['partner' => self::partnerOf($caller, false)]),
            'DELETE /api/v1/partners/{partner}' => fn (User $caller) => self::needs(['partners.manage'], ['partner' => self::partnerOf($caller, true)]),
            // PK-06-P3-04: the list with its balances, one party and the list's file on partners.view (the pickers of every role, screens S3, point 1).
            'GET /api/v1/partners' => fn () => self::needs(['partners.view'], body: ['include' => 'balance'],
                sees: fn (TestResponse $r) => is_array($r->json('meta.stats.receivables_total'))),
            'GET /api/v1/partners/{partner}' => fn (User $caller) => self::needs(['partners.view'], ['partner' => self::partnerOf($caller, true)],
                sees: fn (TestResponse $r) => $r->json('data.receivable_balance') === '0.0000'),
            'GET /api/v1/partners/export' => fn () => self::needs(['partners.view'], body: ['format' => 'xlsx']),
            // PK-07-P3-03: one invoice of S3-06 to S3-11 on invoices.view; the drafts and the preview on invoices.create, each write on a new draft of the caller's.
            'GET /api/v1/invoices/{invoice}' => fn (User $caller) => self::needs(['invoices.view'], ['invoice' => self::invoiceOf($caller)]),
            'POST /api/v1/invoices' => fn (User $caller) => self::needs(['invoices.create'], body: self::invoiceForm($caller)),
            'PUT /api/v1/invoices/{invoice}' => fn (User $caller) => self::needs(['invoices.create'], ['invoice' => self::invoiceOf($caller)], self::invoiceForm($caller)),
            'DELETE /api/v1/invoices/{invoice}' => fn (User $caller) => self::needs(['invoices.create'], ['invoice' => self::invoiceOf($caller)]),
            // PK-07-P3-04: the approval on invoices.approve, on a new draft that can be approved.
            'POST /api/v1/invoices/{invoice}/approve' => fn (User $caller) => self::needs(['invoices.approve'], ['invoice' => self::invoiceOf($caller)]),
            // PK-07-P3-05: the lists of S3-05, S3-07 and S3-10 with their strip, the Excel file, one invoice's print and the bulk print on invoices.view.
            'GET /api/v1/invoices' => fn (User $caller) => self::needs(['invoices.view'], body: ['filter' => ['type' => 'sales', 'ids' => [$id = self::invoiceOf($caller)]]],
                sees: fn (TestResponse $r) => $r->json('data.0.id') === $id && $r->json('meta.stats.count.value') === 0),
            'GET /api/v1/invoices/export' => fn () => self::needs(['invoices.view'], body: ['format' => 'xlsx', 'filter' => ['type' => 'sales']]),
            'GET /api/v1/invoices/print' => fn (User $caller) => self::needs(['invoices.view'], body: ['filter' => ['ids' => [self::invoiceOf($caller)]]]),
            'GET /api/v1/invoices/{invoice}/export' => fn (User $caller) => self::needs(['invoices.view'], ['invoice' => self::invoiceOf($caller)], ['format' => 'pdf']),
            'POST /api/v1/invoices/preview' => fn (User $caller) => self::needs(['invoices.create'], body: self::invoiceForm($caller),
                sees: fn (TestResponse $r) => $r->json('data.total') === '100.0000'),
            // PK-07-P3-07: the attachments, on the abilities of their document (config/attachables.php), here a draft invoice; the
            // files go to a fake disk. AttachmentsTest walks the same four on a journal entry's.
            'GET /api/v1/attachments' => fn (User $caller) => self::needs(['invoices.view'], body: ['filter' => ['attachable_type' => 'invoices', 'attachable_id' => self::invoiceOf($caller)]]),
            'POST /api/v1/attachments' => function (User $caller) {
                Storage::fake('private');

                return self::needs(['invoices.create'], body: ['attachable_type' => 'invoices', 'attachable_id' => self::invoiceOf($caller), 'file' => IsolationMap::png()]);
            },
            'GET /api/v1/attachments/{attachment}' => fn (User $caller) => self::needs(['invoices.view'], ['attachment' => self::attachmentOf($caller)]),
            'DELETE /api/v1/attachments/{attachment}' => fn (User $caller) => self::needs(['invoices.create'], ['attachment' => self::attachmentOf($caller)]),
            // PK-06-P3-05: the cash boxes and banks of S3-04, listed by cash-accounts.manage and the voucher and cheque pickers and
            // filters (screens S3-04 part 5), the balance and strip for cash-accounts.manage only; written on cash-accounts.manage,
            // each write on a new cash account of the caller's on a new ledger that nothing points at.
            'GET /api/v1/cash-accounts' => function (User $caller) {
                self::cashAccountOf($caller, true);
                $manages = $caller->hasAbility('cash-accounts.manage');

                return self::needs(['cash-accounts.manage', ...self::CASH_PICKERS], body: ['include' => 'balance'],
                    sees: fn (TestResponse $r) => is_array($r->json('meta.stats.cash_total')) === $manages && is_string($r->json('data.0.balance')) === $manages);
            },
            'POST /api/v1/cash-accounts' => fn (User $caller) => self::needs(['cash-accounts.manage'], body: self::cashAccountForm($caller)),
            'PUT /api/v1/cash-accounts/{cashAccount}' => fn (User $caller) => self::needs(['cash-accounts.manage'], ['cashAccount' => self::cashAccountOf($caller, true)],
                ['name' => 'صندوق معدَّل']),
            'POST /api/v1/cash-accounts/{cashAccount}/deactivate' => fn (User $caller) => self::needs(['cash-accounts.manage'], ['cashAccount' => self::cashAccountOf($caller, true)]),
            'POST /api/v1/cash-accounts/{cashAccount}/activate' => fn (User $caller) => self::needs(['cash-accounts.manage'], ['cashAccount' => self::cashAccountOf($caller, false)]),
            'DELETE /api/v1/cash-accounts/{cashAccount}' => fn (User $caller) => self::needs(['cash-accounts.manage'], ['cashAccount' => self::cashAccountOf($caller, true)]),
            // PK-10: the company's subscription page and its renewal request (S5-01) are the owner's.
            'GET /api/v1/subscription' => fn () => self::needs(['subscription.manage']),
            'POST /api/v1/subscription/renewal-request' => fn () => self::needs(['subscription.manage'],
                body: ['plan_id' => Plan::query()->where('code', 'starter')->value('id'), 'billing_cycle' => 'yearly']),
        ];
    }

    /**
     * A route that a user holding any of $abilities may call.
     *
     * @param  list<string>  $abilities
     * @param  array<string, int|string>  $path
     * @param  array<string, mixed>  $body
     * @param  (Closure(TestResponse<Response>, string): bool)|null  $sees  checks a successful answer, given the caller's role
     * @return AbilityCase
     */
    public static function needs(array $abilities, array $path = [], array $body = [], ?Closure $sees = null): array
    {
        return ['abilities' => $abilities, 'path' => $path, 'body' => $body] + ($sees ? ['sees' => $sees] : []);
    }

    /**
     * A route of the signed-in user's own account: every role succeeds.
     *
     * @param  array<string, int|string>  $path
     * @param  array<string, mixed>  $body
     * @return AbilityCase
     */
    public static function signedIn(array $path = [], array $body = []): array
    {
        return self::needs(self::SIGNED_IN, $path, $body);
    }

    /**
     * A route every user of the company may call, though it is not their own account (the logo, the
     * branch list; docs/packages/PK-03.md section 1): every role holds at least one ability of C5, so
     * every role succeeds; the platform owner, who holds none, is refused by its policy.
     *
     * @param  array<string, int|string>  $path
     * @param  array<string, mixed>  $body
     * @return AbilityCase
     */
    public static function companyUser(array $path = [], array $body = []): array
    {
        return self::needs(Abilities::all(), $path, $body);
    }

    /** Whether $name ("METHOD /uri") is a route of the signed-in user's own account. */
    public static function isOwn(string $name): bool
    {
        return array_filter(self::OWN_ROUTES, fn (string $own) => fnmatch($own, $name)) !== [];
    }

    private static function roleOf(User $user, string $key): int
    {
        return app(TenantContext::class)->run((int) $user->tenant_id, fn () => (int) Role::query()->where('key', $key)->value('id'));
    }

    /** A new final account of $user's company that nothing points at, switched on or off; its id. */
    private static function accountOf(User $user, bool $active): int
    {
        return app(TenantContext::class)->run((int) $user->tenant_id, function () use ($active): int {
            $account = Account::factory()->create();
            $account->forceFill(['is_active' => $active])->save();

            return $account->id;
        });
    }

    /**
     * March 2026 of a new final account of $user's company.
     *
     * @return array<string, mixed>
     */
    private static function ledgerQuery(User $user): array
    {
        return ['filter' => ['account_id' => self::accountOf($user, true), 'date_from' => '2026-03-01', 'date_to' => '2026-03-31']];
    }

    /** A new final center of $user's company that nothing points at, switched on or off; its id. */
    private static function centerOf(User $user, bool $active): int
    {
        return app(TenantContext::class)->run((int) $user->tenant_id, function () use ($active): int {
            $center = CostCenter::factory()->create();
            $center->forceFill(['is_active' => $active])->save();

            return $center->id;
        });
    }

    /**
     * The body of the dialog of S2-08: a final center at the top level.
     *
     * @return array<string, mixed>
     */
    public static function centerForm(string $code): array
    {
        return ['parent_id' => null, 'code' => $code, 'name' => 'مركز '.$code, 'is_group' => false];
    }

    /** A new tax of $user's company on its VAT accounts, no default and named by nothing, switched on or off; its id. */
    private static function taxOf(User $user, bool $active): int
    {
        return app(TenantContext::class)->run((int) $user->tenant_id, function () use ($user, $active): int {
            $tax = Tax::create(['name' => 'ضريبة', 'rate' => '10'] + self::taxForm($user, 'T'.Tax::query()->count()));
            $tax->forceFill(['is_active' => $active])->save();

            return $tax->id;
        });
    }

    /**
     * The body of the dialog of S3-03 in $user's company: a rate of 0 on its VAT accounts.
     *
     * @return array<string, mixed>
     */
    public static function taxForm(User $user, string $code): array
    {
        return app(TenantContext::class)->run((int) $user->tenant_id, fn (): array => ['code' => $code, 'name' => 'ضريبة '.$code, 'rate' => '0',
            'sales_account_id' => Account::query()->where('system_key', 'vat_output')->value('id'),
            'purchase_account_id' => Account::query()->where('system_key', 'vat_input')->value('id')]);
    }

    /** A new customer of $user's company on its receivables account, named by nothing, switched on or off; its id. */
    private static function partnerOf(User $user, bool $active): int
    {
        return app(TenantContext::class)->run((int) $user->tenant_id, function () use ($active): int {
            $partner = Partner::factory()->create();
            $partner->forceFill(['is_active' => $active])->save();

            return $partner->id;
        });
    }

    /**
     * The body of S3-02: a customer on the receivables account (an empty one is filled by the server).
     *
     * @param  array<string, mixed>  $with
     * @return array<string, mixed>
     */
    public static function partnerForm(string $code, array $with = []): array
    {
        return $with + ['code' => $code, 'name' => 'طرف '.$code, 'is_customer' => true, 'is_supplier' => false];
    }

    /** A new cash box of $user's company on a new ledger in its base currency, named by nothing, switched on or off; its id. */
    private static function cashAccountOf(User $user, bool $active): int
    {
        return app(TenantContext::class)->run((int) $user->tenant_id, function () use ($active): int {
            $box = CashAccount::factory()->create();
            $box->forceFill(['is_active' => $active])->save();

            return $box->id;
        });
    }

    /**
     * The body of the dialog of S3-04 in $user's company: a cash box on a new final asset account in its base currency.
     *
     * @return array<string, mixed>
     */
    public static function cashAccountForm(User $user): array
    {
        return app(TenantContext::class)->run((int) $user->tenant_id, function (): array {
            $currency = (int) Currency::query()->where('is_base', true)->value('id');

            return ['type' => 'cash', 'name' => 'صندوق جديد', 'currency_id' => $currency,
                'account_id' => Account::factory()->create(['currency_id' => $currency])->id];
        });
    }

    /** A new foreign currency of $user's company, switched on or off; its id. */
    private static function currencyOf(User $user, bool $active): int
    {
        return app(TenantContext::class)->run((int) $user->tenant_id, fn () => Currency::factory()->create(['is_active' => $active])->id);
    }

    /** A new year of $user's company that gave no number, with no period or sequence; its id. */
    private static function yearOf(User $user): int
    {
        $year = (string) (5000 + $user->id);

        return app(TenantContext::class)->run((int) $user->tenant_id, fn () => FiscalYear::factory()
            ->create(['name' => $year, 'start_date' => "{$year}-01-01", 'end_date' => "{$year}-12-31"])->id);
    }

    /** A new one-month year of $user's company, named 1000 plus the user's id, its January locked and every earlier open year closed. */
    private static function closableYearOf(User $user): int
    {
        $period = self::januaryOf($user, 1000, true);

        return app(TenantContext::class)->run((int) $user->tenant_id, function () use ($period): int {
            FiscalYear::query()->where('start_date', '<', $period->start_date)->where('status', 'open')->update(['status' => 'closed']);

            return $period->fiscal_year_id;
        });
    }

    /** The January of a new one-month year of $user's company named $base plus the user's id, open or locked. */
    private static function januaryOf(User $user, int $base, bool $locked): Period
    {
        $year = (string) ($base + $user->id);

        return app(TenantContext::class)->run((int) $user->tenant_id, fn () => Period::factory()
            ->for(FiscalYear::factory()->state(['name' => $year, 'start_date' => "{$year}-01-01", 'end_date' => "{$year}-01-31"]))
            ->create(['name' => "كانون الثاني {$year}", 'start_date' => "{$year}-01-01", 'end_date' => "{$year}-01-31"]
                + ($locked ? ['status' => 'locked', 'locked_at' => now(), 'locked_by' => $user->id] : [])));
    }

    /** A new rate of a new foreign currency of $user's company, on 01/03/2026. */
    private static function rateOf(User $user): ExchangeRate
    {
        return app(TenantContext::class)->run((int) $user->tenant_id, fn () => ExchangeRate::factory()->create(['created_by' => $user->id]));
    }

    /**
     * The body of the account form of S2-02: a final expense account at the top, with the code $code.
     *
     * @return array<string, mixed>
     */
    public static function accountForm(string $code): array
    {
        return ['parent_id' => null, 'code' => $code, 'name_ar' => 'حساب '.$code, 'type' => 'expense', 'normal_balance' => 'debit', 'is_group' => false];
    }

    /**
     * The body of the journal entry form of S2-06 in $user's company, dated 10/03/2026 in its year 2026 (made once):
     * 1101 debit and 3101 credit 100.00 in the base currency.
     *
     * @return array<string, mixed>
     */
    public static function entryForm(User $user): array
    {
        return app(TenantContext::class)->run((int) $user->tenant_id, function (): array {
            if (! FiscalYear::query()->where('name', '2026')->exists()) {
                app(FiscalYearService::class)->create(['name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31']);
            }
            $line = fn (string $code, string $debit, string $credit) => ['account_id' => (int) Account::query()->where('code', $code)->value('id'),
                'cost_center_id' => null, 'description' => null, 'currency_id' => (int) Currency::query()->where('is_base', true)->value('id'),
                'exchange_rate' => null, 'debit' => $debit, 'credit' => $credit];

            return ['entry_date' => '2026-03-10', 'branch_id' => null, 'description' => 'قيد يدوي', 'reference' => null,
                'lines' => [$line('1101', '100.00', '0'), $line('3101', '0', '100.00')]];
        });
    }

    /**
     * The body of the sales invoice form of S3-06 in $user's company, dated 10/03/2026 in its year 2026 (made once): customer
     * C-MAP (made once), one line 1 × 100.00 on 4101 with no tax, in the base currency.
     *
     * @return array<string, mixed>
     */
    public static function invoiceForm(User $user): array
    {
        return app(TenantContext::class)->run((int) $user->tenant_id, function (): array {
            if (! FiscalYear::query()->where('name', '2026')->exists()) {
                app(FiscalYearService::class)->create(['name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31']);
            }
            $customer = Partner::query()->where('code', 'C-MAP')->value('id') ?? Partner::factory()->customer()->create(['code' => 'C-MAP'])->id;

            return ['type' => 'sales', 'partner_id' => $customer, 'invoice_date' => '2026-03-10', 'due_date' => null,
                'currency_id' => (int) Currency::query()->where('is_base', true)->value('id'), 'exchange_rate' => null, 'prices_include_tax' => false,
                'branch_id' => null, 'reference' => null, 'notes' => null, 'items' => [['description' => 'بند', 'account_id' => (int) Account::query()
                    ->where('code', '4101')->value('id'), 'cost_center_id' => null, 'quantity' => '1', 'unit_price' => '100.00', 'discount_amount' => null, 'tax_id' => null]]];
        });
    }

    /** A new draft of invoiceForm() in $user's company, written by $user, ready to approve; its id. */
    private static function invoiceOf(User $user): int
    {
        $form = self::invoiceForm($user);

        return app(TenantContext::class)->run((int) $user->tenant_id, function () use ($user, $form): int {
            $invoice = Invoice::factory()->create([...Arr::except($form, ['items', 'exchange_rate']), 'created_by' => $user->id]);
            $invoice->items()->create([...$form['items'][0], 'line_no' => 1, 'discount_amount' => '0', 'line_subtotal' => '100', 'line_total' => '100']);

            return $invoice->id;
        });
    }

    /** A new attachment of a new draft invoice of $user's company, its file on a fake disk; its id. */
    public static function attachmentOf(User $user): int
    {
        Storage::fake('private');
        $attachment = app(TenantContext::class)->run((int) $user->tenant_id, fn () => Attachment::factory()->create(['attachable_id' => Invoice::factory(), 'uploaded_by' => $user->id]));
        Storage::disk('private')->put($attachment->path, 'x');

        return $attachment->id;
    }

    /** A new draft of $user's company with no line, written by $user; its id. */
    private static function draftOf(User $user): int
    {
        return app(TenantContext::class)->run((int) $user->tenant_id, fn () => JournalEntry::factory()->create(['created_by' => $user->id])->id);
    }

    /** A new balanced draft of entryForm() in $user's company, written by $user, or that draft posted; its id. */
    public static function entryOf(User $user, bool $posted): int
    {
        $form = self::entryForm($user);

        return app(TenantContext::class)->run((int) $user->tenant_id, function () use ($user, $form, $posted): int {
            $signedIn = Auth::user();
            Auth::setUser($user); // PostingService writes created_by and posted_by from the signed-in user
            try {
                $posting = app(PostingService::class);
                $draft = $posting->saveDraft(Arr::except($form, 'lines'), $form['lines']);

                return ($posted ? $posting->post($draft) : $draft)->id;
            } finally {
                $signedIn === null ? Auth::forgetGuards() : Auth::setUser($signedIn);
            }
        });
    }

    /** A new branch of $user's company that nothing points at, switched on or off; its id. */
    private static function branchOf(User $user, bool $active): int
    {
        return app(TenantContext::class)->run((int) $user->tenant_id, fn () => Branch::factory()->create(['is_active' => $active])->id);
    }

    /** Sets $user switched on or off, whatever an earlier line left, and answers the id. */
    private static function active(User $user, bool $active): int
    {
        User::forSignIn()->whereKey($user->id)->update(['is_active' => $active]);

        return $user->id;
    }

    /** Turns two-factor off for $user, whatever an earlier line left. */
    private static function twoFactorOff(User $user): void
    {
        User::forSignIn()->whereKey($user->id)->update(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null]);
    }
}
