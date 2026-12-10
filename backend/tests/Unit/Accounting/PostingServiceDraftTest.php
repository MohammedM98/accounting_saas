<?php

namespace Tests\Unit\Accounting\PostingServiceDraft;

use App\Modules\Accounting\Enums\JournalEntryStatus;
use App\Modules\Accounting\Enums\JournalEntryType;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Models\Period;
use App\Modules\Accounting\Posting\LineRules;
use App\Modules\Accounting\Services\FiscalYearService;
use App\Modules\Accounting\Services\PeriodLockService;
use App\Modules\Accounting\Services\PostingService;
use App\Modules\Accounting\Support\JournalWriteGuard;
use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\RegistrationService;
use App\Support\Exceptions\ApiException;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\AssertionFailedError;

/*
| PostingService::saveDraft and deleteDraft (docs/packages/PK-05.md section 1, PK-05-P3-02) and the line
| checks of LineRules they share with posting: V-04, V-10, V-11, V-13, V-14, decision 95, the
| switched-off currency and branch, the rate's range, at most 500 lines; the date checks of V-12 and
| R-03 for a draft; a draft re-read under its row lock, so a posted entry is never changed (R-02).
| The company of section 2: the seeded chart, ILS the base, 2026 with twelve periods, 1111 limited to
| USD, cost centers 10 (group) and 11 (final).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    $owner = app(RegistrationService::class)->register(['name' => 'شركة الأمل للتجارة', 'base_currency_code' => 'ILS'],
        ['name' => 'سامي', 'email' => 'owner@amal.test', 'password' => 'amal2026pass']);
    Auth::forgetGuards();
    app(TenantContext::class)->set((int) $owner->tenant_id);
    Auth::setUser($owner);
    app(FiscalYearService::class)->create(['name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31']);
    Account::create(['parent_id' => acc('1110')->id, 'code' => '1111', 'name_ar' => 'بنك فلسطين', 'type' => 'asset',
        'normal_balance' => 'debit', 'level' => 4, 'currency_id' => cur('USD')->id]);
    $group = CostCenter::create(['code' => '10', 'name' => 'الإدارة', 'is_group' => true]);
    CostCenter::create(['parent_id' => $group->id, 'code' => '11', 'name' => 'فرع رام الله']);
});

afterEach(fn () => app(TenantContext::class)->clear());

function acc(string $code): Account
{
    return Account::query()->where('code', $code)->firstOrFail();
}

function cur(string $code): Currency
{
    return Currency::query()->where('code', $code)->firstOrFail();
}

function center(string $code): CostCenter
{
    return CostCenter::query()->where('code', $code)->firstOrFail();
}

function owner(): User
{
    /** @var User */
    return Auth::user();
}

/**
 * @param  array<string, mixed>  $with
 * @return array<string, mixed>
 */
function head(array $with = []): array
{
    return [...['entry_date' => '2026-03-10', 'branch_id' => Branch::query()->value('id'), 'description' => 'قيد يدوي', 'reference' => null], ...$with];
}

/**
 * One line, ILS unless said.
 *
 * @param  array<string, mixed>  $with
 * @return array<string, mixed>
 */
function line(string $account, ?string $debit, ?string $credit = '0', array $with = []): array
{
    return [...['account_id' => acc($account)->id, 'cost_center_id' => null, 'description' => null, 'currency_id' => cur('ILS')->id,
        'exchange_rate' => null, 'debit' => $debit, 'credit' => $credit], ...$with];
}

function service(): PostingService
{
    return app(PostingService::class);
}

/** Expects $fn to throw ApiException $code, with $field among its errors when given; nothing written. */
function refused(callable $fn, string $code, ?string $field = null, int $status = 422): void
{
    $entries = JournalEntry::count();
    $lines = JournalLine::count();
    try {
        $fn();
    } catch (ApiException $e) {
        expect($e->errorCode)->toBe($code)->and($e->status)->toBe($status);
        if ($field !== null) {
            expect($e->errors)->toHaveKey($field);
        }
        expect(JournalEntry::count())->toBe($entries)->and(JournalLine::count())->toBe($lines)
            ->and(JournalWriteGuard::isOpen())->toBeFalse();

        return;
    }
    throw new AssertionFailedError("Expected ApiException {$code}.");
}

/** A saved draft marked posted behind the service's back, as a post in another request would. */
function postBehind(JournalEntry $draft): void
{
    $year = FiscalYear::query()->firstOrFail();
    $period = Period::query()->where('number', 3)->firstOrFail();
    $copy = JournalEntry::query()->findOrFail($draft->id);
    JournalWriteGuard::run(fn () => $copy->forceFill(['status' => 'posted', 'fiscal_year_id' => $year->id, 'period_id' => $period->id,
        'number' => 'JV-2026-00001', 'total_debit' => '100.0000', 'total_credit' => '100.0000', 'posted_by' => owner()->id,
        'posted_at' => now()])->save());
}

it('V-11 saves an unbalanced draft and a one-line draft', function () {
    $unbalanced = service()->saveDraft(head(), [line('1101', '100.00'), line('3101', '0', '90.00')]);
    $single = service()->saveDraft(head(), [line('1101', '100.00')]);

    expect($unbalanced->status)->toBe(JournalEntryStatus::Draft)
        ->and($unbalanced->type)->toBe(JournalEntryType::Manual)
        ->and($unbalanced->number)->toBeNull()
        ->and($unbalanced->period_id)->toBeNull()
        ->and($unbalanced->fiscal_year_id)->toBeNull()
        ->and($unbalanced->created_by)->toBe(owner()->id)
        ->and($unbalanced->lines()->count())->toBe(2)
        ->and($single->lines()->count())->toBe(1)
        ->and(JournalWriteGuard::isOpen())->toBeFalse()
        ->and(AuditLog::query()->where('auditable_type', 'journal_entries')->where('event', 'created')->count())->toBe(2);
});

it('saves line_no in array order and base amounts 0', function () {
    $draft = service()->saveDraft(head(), [
        line('3101', '0', '370.00'),
        line('1111', '100.00', null, ['currency_id' => cur('USD')->id, 'exchange_rate' => '3.70', 'cost_center_id' => center('11')->id]),
        line('1101', '5.00', '', ['exchange_rate' => '2']), // a base-currency line's rate becomes 1
    ]);

    $all = $draft->lines()->get();
    $lines = $all->all();
    expect($all->pluck('line_no')->all())->toBe([1, 2, 3])
        ->and($all->pluck('account_id')->all())->toBe([acc('3101')->id, acc('1111')->id, acc('1101')->id])
        ->and($all->pluck('base_debit')->unique()->all())->toBe(['0.0000'])
        ->and($all->pluck('base_credit')->unique()->all())->toBe(['0.0000'])
        ->and($lines[1]->exchange_rate)->toBe('3.70000000')
        ->and($lines[1]->cost_center_id)->toBe(center('11')->id)
        ->and($lines[2]->exchange_rate)->toBe('1.00000000')
        ->and($lines[2]->credit)->toBe('0.0000')
        ->and($lines[0]->credit)->toBe('370.0000');
});

it('replaces every line on save', function () {
    $draft = service()->saveDraft(head(), [line('1101', '100.00'), line('3101', '0', '90.00'), line('5206', '1.00')]);
    $old = $draft->lines()->pluck('id')->all();

    $saved = service()->saveDraft(head(['description' => 'قيد معدَّل', 'entry_date' => '2026-04-02']), [line('5206', '7.50')], $draft);

    $lines = $saved->lines()->get()->all();
    expect($saved->id)->toBe($draft->id)
        ->and($saved->refresh()->description)->toBe('قيد معدَّل')
        ->and($saved->entry_date->toDateString())->toBe('2026-04-02')
        ->and($saved->created_by)->toBe(owner()->id)
        ->and($lines)->toHaveCount(1)
        ->and($lines[0]->line_no)->toBe(1)
        ->and($lines[0]->debit)->toBe('7.5000')
        ->and(JournalLine::query()->whereKey($old)->count())->toBe(0)
        ->and(JournalEntry::count())->toBe(1)
        // Every old line leaves its own deleted row (decision 98).
        ->and(AuditLog::query()->where('auditable_type', 'journal_lines')->where('event', 'deleted')->count())->toBe(3)
        ->and(AuditLog::query()->where('auditable_type', 'journal_entries')->where('event', 'updated')->count())->toBe(1);
});

it('deletes a draft and its lines', function () {
    $draft = service()->saveDraft(head(), [line('1101', '100.00'), line('3101', '0', '90.00')]);

    service()->deleteDraft($draft);

    expect(JournalEntry::count())->toBe(0)
        ->and(JournalLine::count())->toBe(0)
        ->and(JournalWriteGuard::isOpen())->toBeFalse()
        ->and(AuditLog::query()->where('auditable_type', 'journal_lines')->where('event', 'deleted')->count())->toBe(2)
        ->and(AuditLog::query()->where('auditable_type', 'journal_entries')->where('event', 'deleted')->count())->toBe(1);
});

it('R-03 refuses a draft dated in a locked period', function () {
    $draft = service()->saveDraft(head(['entry_date' => '2026-03-15']), [line('1101', '100.00')]);
    foreach ([1, 2, 3] as $number) {
        app(PeriodLockService::class)->lock(Period::query()->where('number', $number)->firstOrFail(), owner());
    }

    refused(fn () => service()->saveDraft(head(['entry_date' => '2026-03-15']), [line('1101', '100.00')]), 'period_locked', 'entry_date', 409);
    refused(fn () => service()->saveDraft(head(['entry_date' => '2026-03-15']), [line('1101', '50.00')], $draft), 'period_locked', 'entry_date', 409);
    expect($draft->lines()->value('debit'))->toBe('100.0000');
});

it('V-12 refuses a date outside every year', function () {
    refused(fn () => service()->saveDraft(head(['entry_date' => '2025-12-15']), [line('1101', '100.00')]), 'date_outside_fiscal_year', 'entry_date');
    refused(fn () => service()->saveDraft(head(['entry_date' => '2027-01-01']), [line('1101', '100.00')]), 'date_outside_fiscal_year', 'entry_date');
});

it('V-12 refuses a draft in a closed year with year_closed', function () {
    // Closed through the row alone: the check reads the year, not only its period.
    $year = FiscalYear::query()->firstOrFail();
    $year->forceFill(['status' => 'closed'])->save();

    refused(fn () => service()->saveDraft(head(['entry_date' => '2026-12-20']), [line('1101', '100.00')]), 'year_closed', 'entry_date', 409);
});

it('V-04 refuses a switched-off account', function () {
    $account = acc('5206');
    $account->is_active = false;
    $account->save();

    refused(fn () => service()->saveDraft(head(), [line('1101', '100.00'), line('5206', '0', '100.00')]), 'account_inactive', 'lines.1.account_id');
});

it('V-10 refuses both sides, no side and a negative side', function () {
    foreach ([['100.00', '100.00'], ['0', '0'], ['0', null], [null, ''], ['-5.00', '0'], ['0', '-5.00']] as [$debit, $credit]) {
        refused(fn () => service()->saveDraft(head(), [line('1101', $debit, $credit)]), 'line_amount_invalid', 'lines.0.debit');
    }
});

it('V-13 refuses a group account, a group cost center and a cheque account', function () {
    refused(fn () => service()->saveDraft(head(), [line('11', '100.00')]), 'account_not_postable', 'lines.0.account_id');
    refused(fn () => service()->saveDraft(head(), [line('1101', '100.00', '0', ['cost_center_id' => center('10')->id])]),
        'cost_center_not_postable', 'lines.0.cost_center_id');
    foreach (['1103', '1104', '2102'] as $cheque) {
        refused(fn () => service()->saveDraft(head(), [line($cheque, '100.00')]), 'account_reserved', 'lines.0.account_id');
    }
    $center = center('11');
    $center->is_active = false;
    $center->save();
    refused(fn () => service()->saveDraft(head(), [line('1101', '100.00', '0', ['cost_center_id' => $center->id])]),
        'cost_center_not_postable', 'lines.0.cost_center_id');
    // An account or a center of no row of this company.
    refused(fn () => service()->saveDraft(head(), [line('1101', '100.00', '0', ['account_id' => 999999])]), 'account_not_postable', 'lines.0.account_id');
    refused(fn () => service()->saveDraft(head(), [line('1101', '100.00', '0', ['cost_center_id' => 999999])]),
        'cost_center_not_postable', 'lines.0.cost_center_id');
});

it('V-13 postNew of an opening entry refuses a cheque account', function () {
    // The check postNew runs (PK-05-P3-03 builds postNew itself): an opening entry is refused the cheque
    // accounts as a manual one is; a voucher's and a cheque event's entries move them.
    $lines = [line('1103', '100.00'), line('3104', '0', '100.00')];
    $rules = app(LineRules::class);

    refused(fn () => $rules->check(head(), $lines, JournalEntryType::Opening), 'account_reserved', 'lines.0.account_id');
    refused(fn () => $rules->check(head(), $lines, JournalEntryType::Manual), 'account_reserved', 'lines.0.account_id');
    $rules->check(head(), $lines, JournalEntryType::Receipt);
    $rules->check(head(), $lines, JournalEntryType::Cheque);
    expect(true)->toBeTrue();
});

it('V-14 refuses a currency the account does not take and a foreign line without a rate', function () {
    refused(fn () => service()->saveDraft(head(), [line('1111', '370.00')]), 'line_currency_mismatch', 'lines.0.currency_id');
    refused(fn () => service()->saveDraft(head(), [line('1111', '100.00', '0', ['currency_id' => cur('USD')->id])]), 'rate_required', 'lines.0.exchange_rate');
    refused(fn () => service()->saveDraft(head(), [line('1101', '100.00', '0', ['currency_id' => cur('USD')->id, 'exchange_rate' => ''])]),
        'rate_required', 'lines.0.exchange_rate');
});

it('refuses a rate of 0 and a negative rate with rate_invalid, and a rate of 9 decimals with validation_failed', function () {
    $usd = fn (string $rate) => [line('1111', '100.00', '0', ['currency_id' => cur('USD')->id, 'exchange_rate' => $rate])];

    refused(fn () => service()->saveDraft(head(), $usd('0')), 'rate_invalid', 'lines.0.exchange_rate');
    refused(fn () => service()->saveDraft(head(), $usd('0.00000000')), 'rate_invalid', 'lines.0.exchange_rate');
    refused(fn () => service()->saveDraft(head(), $usd('-3.70')), 'rate_invalid', 'lines.0.exchange_rate');
    refused(fn () => service()->saveDraft(head(), $usd('3.123456789')), 'validation_failed', 'lines.0.exchange_rate');
    refused(fn () => service()->saveDraft(head(), $usd('12345678901')), 'validation_failed', 'lines.0.exchange_rate');
    refused(fn () => service()->saveDraft(head(), $usd('3,70')), 'validation_failed', 'lines.0.exchange_rate');
    expect(service()->saveDraft(head(), $usd('3.12345678'))->lines()->value('exchange_rate'))->toBe('3.12345678');
});

it('refuses USD 10.125 with invalid_amount and saves JOD 10.125 (decision 95)', function () {
    $usd = ['currency_id' => cur('USD')->id, 'exchange_rate' => '3.70'];
    $jod = ['currency_id' => cur('JOD')->id, 'exchange_rate' => '5.20'];

    refused(fn () => service()->saveDraft(head(), [line('1101', '10.125', '0', $usd)]), 'invalid_amount', 'lines.0.debit');
    refused(fn () => service()->saveDraft(head(), [line('1101', '0', '10.125', $usd)]), 'invalid_amount', 'lines.0.credit');
    refused(fn () => service()->saveDraft(head(), [line('1101', '10.12345')]), 'invalid_amount', 'lines.0.debit');
    refused(fn () => service()->saveDraft(head(), [line('1101', '1e3')]), 'invalid_amount', 'lines.0.debit');

    expect(service()->saveDraft(head(), [line('1101', '10.125', '0', $jod)])->lines()->value('debit'))->toBe('10.1250')
        ->and(service()->saveDraft(head(), [line('1101', '10.12', '0', $usd)])->lines()->value('debit'))->toBe('10.1200')
        // Trailing zeros are no decimal places: 10.120 is 10.12 (decision 110).
        ->and(service()->saveDraft(head(), [line('1101', '10.120', '0', $usd)])->lines()->value('debit'))->toBe('10.1200');
});

it('refuses a switched-off currency or branch and a 501st line', function () {
    $jod = cur('JOD');
    $jod->is_active = false;
    $jod->save();
    refused(fn () => service()->saveDraft(head(), [line('1101', '10.000', '0', ['currency_id' => $jod->id, 'exchange_rate' => '5.20'])]),
        'validation_failed', 'lines.0.currency_id');

    $branch = Branch::query()->firstOrFail();
    $off = Branch::create(['code' => 'B2', 'name' => 'فرع نابلس']);
    $off->is_active = false;
    $off->save();
    refused(fn () => service()->saveDraft(head(['branch_id' => $off->id]), [line('1101', '100.00')]), 'validation_failed', 'branch_id');
    refused(fn () => service()->saveDraft(head(['branch_id' => 999999]), [line('1101', '100.00')]), 'validation_failed', 'branch_id');

    $many = array_fill(0, 501, line('1101', '1.00'));
    refused(fn () => service()->saveDraft(head(), $many), 'validation_failed', 'lines');
    expect(service()->saveDraft(head(['branch_id' => $branch->id]), array_slice($many, 0, 500))->lines()->count())->toBe(500);
});

it('refuses to delete or save a posted entry with entry_not_draft', function () {
    $draft = service()->saveDraft(head(), [line('1101', '100.00'), line('3101', '0', '100.00')]);
    postBehind($draft);
    $posted = JournalEntry::query()->findOrFail($draft->id);
    $before = [$posted->getAttributes(), $posted->lines()->get()->map->getAttributes()->all()];

    refused(fn () => service()->saveDraft(head(), [line('1101', '50.00')], $posted), 'entry_not_draft', null, 409);
    refused(fn () => service()->deleteDraft($posted), 'entry_not_draft', null, 409);
    $after = JournalEntry::query()->findOrFail($draft->id);
    expect([$after->getAttributes(), $after->lines()->get()->map->getAttributes()->all()])->toBe($before);
});

it('a draft saved while it is posted answers entry_not_draft', function () {
    // The caller holds the model it read while the entry was a draft; another request has posted it since.
    $stale = service()->saveDraft(head(), [line('1101', '100.00'), line('3101', '0', '100.00')]);
    postBehind($stale);

    expect($stale->status)->toBe(JournalEntryStatus::Draft);
    refused(fn () => service()->saveDraft(head(['description' => 'تغيير']), [line('1101', '50.00')], $stale), 'entry_not_draft', null, 409);
    refused(fn () => service()->deleteDraft($stale), 'entry_not_draft', null, 409);
    expect(JournalEntry::query()->findOrFail($stale->id)->description)->toBe('قيد يدوي')
        ->and(JournalLine::query()->where('journal_entry_id', $stale->id)->pluck('debit')->all())->toBe(['100.0000', '0.0000']);
});

it('saving or deleting a draft that is gone answers not found', function () {
    $draft = service()->saveDraft(head(), [line('1101', '100.00')]);
    service()->deleteDraft($draft);

    expect(fn () => service()->saveDraft(head(), [line('1101', '50.00')], $draft))->toThrow(ModelNotFoundException::class)
        ->and(fn () => service()->deleteDraft($draft))->toThrow(ModelNotFoundException::class)
        ->and(JournalEntry::count())->toBe(0)
        ->and(JournalWriteGuard::isOpen())->toBeFalse();
});
