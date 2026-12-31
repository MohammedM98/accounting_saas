<?php

namespace App\Providers;

use App\Modules\Accounting\Console\AccountingProbe;
use App\Modules\Accounting\Console\BooksCheck;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\ExchangeRate;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\Period;
use App\Modules\Accounting\Models\Tax;
use App\Modules\Accounting\Policies\ReportPolicy;
use App\Modules\Accounting\Support\ControlAccounts;
use App\Modules\Core\Auth\TenantUserProvider;
use App\Modules\Core\Models\Attachment;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Platform\Console\CreatePlatformOwner;
use App\Modules\Platform\Models\Plan;
use App\Modules\Platform\Services\CurrentSubscription;
use App\Modules\Trade\Console\PartnerlessLines;
use App\Modules\Trade\Models\CashAccount;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Models\Partner;
use App\Modules\Trade\Models\Voucher;
use App\Support\Console\SequenceProbe;
use App\Support\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One company per request or job: a scoped instance is forgotten between queued jobs (R-08).
        $this->app->scoped(TenantContext::class);
        // A company's current subscription row is read once per request or job (PK-10 section 1).
        $this->app->scoped(CurrentSubscription::class);
        // The company's control accounts are kept per request or job (PK-06 section 1).
        $this->app->scoped(ControlAccounts::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // R07Test's and FiscalYearsTest's probes run real parallel transactions; they never exist outside the tests.
        if ($this->app->environment('testing')) {
            $this->commands([SequenceProbe::class, AccountingProbe::class]);
        }
        // PK-10: the one way to create the platform owner (no route). PK-05: the invariants of rules section 5.
        $this->commands([CreatePlatformOwner::class, BooksCheck::class, PartnerlessLines::class]);

        // The 'tenant' users provider of config/auth.php.
        Auth::provider('tenant', fn (Application $app, array $config) => new TenantUserProvider($app->make(Hasher::class), $config['model']));
        // Sign-in is the cookie session only (SB-06, conventions C4): Sanctum never reads a bearer
        // token, so one answers 401 like no session (there is no personal_access_tokens table).
        Sanctum::getAccessTokenFromRequestUsing(fn () => null);

        // A model's policy sits in its module: App\Modules\Core\Models\Role → App\Modules\Core\Policies\RolePolicy.
        Gate::guessPolicyNamesUsing(fn (string $model): string => str_replace('\\Models\\', '\\Policies\\', $model).'Policy');
        // The platform owner's routes (SB-01): EnsurePlatformOwner refuses everyone else first; their
        // controllers authorize 'platform' too, as every controller method authorizes (SB-02).
        Gate::define('platform', fn (User $user): bool => $user->is_platform_owner);
        // The reports under /api/v1/reports/ have no model to guess a policy from: 'reports' asks ReportPolicy (PK-05-P3-10).
        Gate::define('reports', [ReportPolicy::class, 'view']);

        // The morph map names a polymorphic source by its table, as source_type and auditable_type have always been written
        // (getTable()), so no stored value changes; not enforced, so an unmapped model keeps its class name (decision 146 (1)).
        Relation::morphMap(['invoices' => Invoice::class, 'journal_entries' => JournalEntry::class, 'vouchers' => Voucher::class]);

        // A {user}, {branch}, {account}, {currency}, {exchangeRate}, {fiscalYear}, {period}, {journalEntry}, {costCenter}, {tax}, {partner}, {cashAccount}, {invoice} or {attachment} of a path is read inside the company. The platform owner has
        // none and holds no company ability: 403, before the read would run without a company
        // (MissingTenant, a 500). Here, not in a routes file: a cached route list (route:cache, as on
        // staging) runs no routes file, and Laravel would fall back to the unguarded implicit binding.
        foreach (['user' => User::class, 'branch' => Branch::class, 'account' => Account::class, 'currency' => Currency::class, 'exchangeRate' => ExchangeRate::class, 'fiscalYear' => FiscalYear::class, 'period' => Period::class, 'journalEntry' => JournalEntry::class, 'costCenter' => CostCenter::class, 'tax' => Tax::class, 'partner' => Partner::class, 'cashAccount' => CashAccount::class, 'invoice' => Invoice::class, 'attachment' => Attachment::class] as $name => $model) {
            Route::bind($name, fn (string $id) => app(TenantContext::class)->has()
                ? $model::query()->findOrFail($id)
                : throw new AuthorizationException);
        }

        // A {company} or {plan} of a platform path (S5-06, S5-07) is read for the platform owner only: anyone
        // else gets 403 before the read, so a company user learns nothing of which companies exist (SB-01).
        Route::bind('company', fn (string $id) => Gate::allows('platform')
            ? Tenant::query()->findOrFail($id)
            : throw new AuthorizationException);
        Route::bind('plan', fn (string $id) => Gate::allows('platform')
            ? Plan::query()->findOrFail($id)
            : throw new AuthorizationException);

        // GET /up answers 200 only when MySQL and Redis both answer; a throw here makes it 500.
        Event::listen(DiagnosingHealth::class, function (): void {
            DB::select('select 1');
            Redis::connection()->ping();
        });
    }
}
