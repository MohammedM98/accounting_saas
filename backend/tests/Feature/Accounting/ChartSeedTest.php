<?php

namespace Tests\Feature\Accounting\ChartSeed;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Services\ChartOfAccounts;
use App\Modules\Accounting\Services\DefaultTaxes;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\RegistrationService;
use App\Modules\Core\Settings\DefaultSettings;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/*
| The seeded chart of accounts (docs/packages/PK-04.md section 1, PK-04-P3-01): ChartOfAccounts, a
| part of config/registration.php after DefaultSettings, writes the 52 accounts of Palestine's chart
| inside the registration's transaction, as the new company: 16 groups and 36 final accounts, the
| eleven system accounts of conventions C7, the empty banks group 1110 (decision 26), parents before
| children, level from the tree, no account limited to a currency, one audit row per account.
*/

uses(RefreshDatabase::class);

beforeEach(fn () => Notification::fake());
afterEach(fn () => app(TenantContext::class)->clear());

/** A company registered as S1-02 does it; its owner. */
function register(string $email = 'owner@alamal.test'): User
{
    $owner = app(RegistrationService::class)->register(['name' => 'شركة الأمل للتجارة', 'base_currency_code' => 'ILS'],
        ['name' => 'سامي', 'email' => $email, 'password' => 'amal2026pass']);
    Auth::forgetGuards(); // registration signs its owner in

    return $owner;
}

/** @return Collection<int, Account> the company's chart, by code, each with its parent */
function chartOf(User $owner): Collection
{
    return app(TenantContext::class)->run((int) $owner->tenant_id, fn () => Account::with('parent', 'children')->orderBy('code')->get());
}

/** A part run before the chart that takes the code 1101, so the seed itself fails on V-01. */
final class TakesCode1101
{
    public function __invoke(Tenant $tenant, User $owner): void
    {
        Account::create(['code' => '1101', 'name_ar' => 'حساب سابق', 'type' => 'asset', 'normal_balance' => 'debit']);
    }
}

it('seeds 52 accounts, 16 groups and 36 final', function () {
    $chart = chartOf(register());

    expect($chart)->toHaveCount(52)
        ->and($chart->where('is_group', true)->pluck('code')->all())
        ->toBe(['1', '11', '1110', '12', '2', '21', '22', '3', '31', '4', '41', '42', '5', '51', '52', '53'])
        ->and($chart->where('is_group', false))->toHaveCount(36)
        ->and($chart->firstWhere('code', '1101')?->only(['name_ar', 'name_en', 'is_active']))
        ->toBe(['name_ar' => 'الصندوق الرئيسي', 'name_en' => 'Main cash box', 'is_active' => true])
        ->and($chart->every(fn (Account $a) => $a->name_en !== null && $a->name_en !== ''))->toBeTrue();

    // Debit for asset and expense, credit for the rest, except the accumulated depreciation 1209.
    foreach ($chart as $account) {
        $debit = (in_array($account->type->value, ['asset', 'expense'], true) xor $account->code === '1209'); // = binds tighter than xor
        expect($account->normal_balance->value)->toBe($debit ? 'debit' : 'credit', "{$account->code}: normal balance");
    }
});

it('seeds the banks group 1110 empty under 11', function () {
    $banks = chartOf(register())->firstWhere('code', '1110');

    expect($banks?->only(['name_ar', 'is_group', 'level']))->toBe(['name_ar' => 'البنوك', 'is_group' => true, 'level' => 3])
        ->and($banks?->parent?->code)->toBe('11')
        ->and($banks?->children)->toHaveCount(0);
});

it('each system key of conventions C7 once, on a final account', function () {
    $chart = chartOf(register());
    $system = $chart->whereNotNull('system_key');

    expect($system->pluck('code', 'system_key')->sortKeys()->all())->toBe([
        'cheques_under_collection' => '1104', 'fx_gain_loss' => '4201', 'notes_payable' => '2102', 'notes_receivable' => '1103',
        'opening_balances' => '3104', 'payables' => '2101', 'receivables' => '1102', 'retained_earnings' => '3103',
        'rounding' => '5302', 'vat_input' => '1105', 'vat_output' => '2103',
    ])->and($system)->toHaveCount(11)
        ->and($system->every(fn (Account $a) => ! $a->is_group))->toBeTrue();
});

it('every parent is a group of the same type and level is depth', function () {
    $chart = chartOf(register());

    expect($chart->whereNull('parent_id')->pluck('code')->all())->toBe(['1', '2', '3', '4', '5'])
        ->and($chart->whereNull('parent_id')->pluck('type')->map->value->all())->toBe(['asset', 'liability', 'equity', 'revenue', 'expense']);
    foreach ($chart as $account) {
        $parent = $account->parent;
        if ($parent === null) {
            expect($account->level)->toBe(1, "{$account->code}: level");

            continue;
        }
        expect($parent->is_group)->toBeTrue("{$account->code}: its parent {$parent->code} is a group")
            ->and($parent->type)->toBe($account->type, "{$account->code}: the type of its parent")
            ->and($account->level)->toBe($parent->level + 1, "{$account->code}: level")
            ->and(str_starts_with($account->code, $parent->code))->toBeTrue("{$account->code}: under {$parent->code}");
    }
    expect($chart->max('level'))->toBe(3);
});

it('no seeded account is limited to a currency', function () {
    expect(chartOf(register())->pluck('currency_id')->unique()->all())->toBe([null]);
});

it('registration writes 143 audit rows', function () {
    // The chart right after the settings, and the tax right after the chart (it needs vat_output and vat_input).
    expect(array_slice(config('registration.parts'), 0, 3))->toBe([DefaultSettings::class, ChartOfAccounts::class, DefaultTaxes::class]);

    $owner = register();
    $logs = DB::table('audit_logs')->where('tenant_id', $owner->tenant_id)->get();
    $accounts = $logs->where('auditable_type', 'accounts');

    // PK-03's 87 rows, one created row per account, the tax and its two settings (PK-06) and the trial of PK-10, written by nobody.
    expect($logs)->toHaveCount(143)
        ->and($logs->where('auditable_type', 'subscriptions'))->toHaveCount(1)
        ->and($logs->where('auditable_type', 'taxes'))->toHaveCount(1)
        ->and($accounts)->toHaveCount(52)
        ->and($accounts->pluck('event')->unique()->all())->toBe(['created'])
        ->and($accounts->pluck('user_id')->unique()->all())->toBe([null])
        ->and($accounts->pluck('auditable_id')->sort()->values()->all())->toBe(chartOf($owner)->pluck('id')->sort()->values()->all());
});

it('a failing seed leaves no company', function () {
    config(['registration.parts' => [DefaultSettings::class, TakesCode1101::class, ChartOfAccounts::class]]);

    $tables = ['tenants', 'currencies', 'branches', 'roles', 'permissions', 'users', 'tenant_settings', 'accounts', 'audit_logs'];

    expect(fn () => register())->toThrow(UniqueConstraintViolationException::class, 'accounts_tenant_id_code_unique');
    expect(collect($tables)->mapWithKeys(fn (string $t) => [$t => DB::table($t)->count()])->all())->toBe(array_fill_keys($tables, 0))
        ->and(app(TenantContext::class)->has())->toBeFalse();
});
