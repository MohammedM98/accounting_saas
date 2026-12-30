<?php

namespace Tests\Support;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Models\Period;
use App\Modules\Accounting\Services\FiscalYearService;
use App\Modules\Accounting\Services\PeriodLockService;
use App\Modules\Accounting\Services\PostingService;
use App\Modules\Accounting\Support\JournalWriteGuard;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\RegistrationService;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Models\Partner;
use App\Modules\Trade\Services\InvoiceService;
use App\Support\Exceptions\ApiException;
use App\Support\TenantContext;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\AssertionFailedError;

/**
 * The company of docs/packages/PK-05.md section 2 for the posting tests: the seeded chart, ILS the
 * base, the year 2026 with twelve periods, 1111 "بنك فلسطين" limited to USD, cost centers 10 (group)
 * and 11 (final); signed in as its owner, in its company context.
 */
final class Books
{
    public static function company(string $email = 'owner@amal.test'): User
    {
        $owner = app(RegistrationService::class)->register(['name' => 'شركة الأمل للتجارة', 'base_currency_code' => 'ILS'],
            ['name' => 'سامي', 'email' => $email, 'password' => 'amal2026pass']);
        Auth::forgetGuards();
        app(TenantContext::class)->set((int) $owner->tenant_id);
        Auth::setUser($owner);
        app(FiscalYearService::class)->create(['name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31']);
        Account::create(['parent_id' => self::acc('1110')->id, 'code' => '1111', 'name_ar' => 'بنك فلسطين', 'type' => 'asset',
            'normal_balance' => 'debit', 'level' => 4, 'currency_id' => self::cur('USD')->id]);
        $group = CostCenter::create(['code' => '10', 'name' => 'الإدارة', 'is_group' => true]);
        CostCenter::create(['parent_id' => $group->id, 'code' => '11', 'name' => 'فرع رام الله']);

        return $owner;
    }

    public static function acc(string $code): Account
    {
        return Account::query()->where('code', $code)->firstOrFail();
    }

    public static function cur(string $code): Currency
    {
        return Currency::query()->where('code', $code)->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $with
     * @return array<string, mixed>
     */
    public static function head(array $with = []): array
    {
        return [...['entry_date' => '2026-03-10', 'branch_id' => Branch::query()->value('id'), 'description' => 'قيد يدوي', 'reference' => null], ...$with];
    }

    /**
     * One line, ILS unless said.
     *
     * @param  array<string, mixed>  $with
     * @return array<string, mixed>
     */
    public static function line(string $account, string $debit, string $credit = '0', array $with = []): array
    {
        return [...['account_id' => self::acc($account)->id, 'cost_center_id' => null, 'description' => null,
            'currency_id' => self::cur('ILS')->id, 'exchange_rate' => null, 'debit' => $debit, 'credit' => $credit], ...$with];
    }

    /**
     * A USD line at $rate.
     *
     * @return array<string, mixed>
     */
    public static function usd(string $account, string $debit, string $credit, string $rate): array
    {
        return self::line($account, $debit, $credit, ['currency_id' => self::cur('USD')->id, 'exchange_rate' => $rate]);
    }

    /**
     * A manual draft dated 10/03/2026 unless said.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @param  array<string, mixed>  $head
     */
    public static function draft(array $lines, array $head = []): JournalEntry
    {
        return self::posting()->saveDraft(self::head($head), $lines);
    }

    /**
     * One invoice line: 1 × $price on $account with no tax unless said.
     *
     * @param  array<string, mixed>  $with
     * @return array<string, mixed>
     */
    public static function item(string $account, string $price, array $with = []): array
    {
        return [...['description' => 'بند', 'account_id' => self::acc($account)->id, 'cost_center_id' => null, 'quantity' => '1',
            'unit_price' => $price, 'discount_amount' => null, 'tax_id' => null], ...$with];
    }

    /**
     * A $type ('sales' or 'purchase') draft of $partner dated 10/03/2026 in ILS unless said, saved by InvoiceService.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<string, mixed>  $head
     */
    public static function invoice(string $type, Partner $partner, array $items, array $head = []): Invoice
    {
        return self::invoices()->saveDraft($type, [...['partner_id' => $partner->id, 'invoice_date' => '2026-03-10', 'due_date' => null,
            'currency_id' => self::cur('ILS')->id, 'exchange_rate' => null, 'prices_include_tax' => false, 'branch_id' => null, 'reference' => null,
            'notes' => null], ...$head], $items);
    }

    /**
     * A draft return of $original dated 20/03/2026 unless said: $quantities by the original's line number.
     *
     * @param  array<int, string>  $quantities
     * @param  array<string, mixed>  $head
     */
    public static function returnOf(Invoice $original, array $quantities, array $head = []): Invoice
    {
        $ids = $original->items()->pluck('id', 'line_no');

        return self::invoices()->saveDraft($original->type->value.'_return', ['original_invoice_id' => $original->id, 'invoice_date' => '2026-03-20', ...$head],
            array_map(fn (int $no, string $quantity) => ['original_item_id' => $ids[$no], 'quantity' => $quantity], array_keys($quantities), $quantities));
    }

    public static function invoices(): InvoiceService
    {
        return app(InvoiceService::class);
    }

    public static function posting(): PostingService
    {
        return app(PostingService::class);
    }

    /**
     * A line PK-05 booked on a control account with no partner, which posting refuses since V-15 (PK-06-P3-06): $entry's
     * line $no, written on an account that is no control account, moved to $account by raw SQL (the base amounts unchanged).
     */
    public static function moveLine(JournalEntry $entry, int $no, string $account): JournalEntry
    {
        DB::table('journal_lines')->where('journal_entry_id', $entry->id)->where('line_no', $no)->update(['account_id' => self::acc($account)->id]);

        return $entry;
    }

    /**
     * 600 more drafts like $draft, written straight to the tables, and MySQL's statistics read again: among so many drafts
     * and so few posted entries MySQL would start a read of the booked lines from the posted entries, and lock no draft.
     */
    public static function crowd(JournalEntry $draft): void
    {
        $row = fn (string $table, string $key) => DB::table($table)->where($key, $draft->id)->get()->map(fn (object $row) => Arr::except((array) $row, 'id'));
        $head = $row('journal_entries', 'id')->sole();
        $lines = $row('journal_lines', 'journal_entry_id');
        DB::table('journal_entries')->insert(array_fill(0, 600, $head));
        foreach (DB::table('journal_entries')->where('id', '>', $draft->id)->where('status', 'draft')->pluck('id')->chunk(200) as $ids) {
            DB::table('journal_lines')->insert($ids->crossJoin($lines)->map(fn (array $pair) => [...$pair[1], 'journal_entry_id' => $pair[0]])->all());
        }
        DB::select('analyze table journal_entries, journal_lines');
    }

    /** Locks periods 1 to $through of 2026, in order, as the owner. */
    public static function lockThrough(int $through): void
    {
        /** @var User $owner */
        $owner = Auth::user();
        foreach (range(1, $through) as $number) {
            app(PeriodLockService::class)->lock(Period::query()->where('number', $number)->firstOrFail(), $owner);
        }
    }

    /** Expects $fn to throw ApiException $code ($status), with $field among its errors when given; nothing written, the guard closed. */
    public static function refused(callable $fn, string $code, ?string $field = null, int $status = 422): ApiException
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

            return $e;
        }
        throw new AssertionFailedError("Expected ApiException {$code}.");
    }
}
