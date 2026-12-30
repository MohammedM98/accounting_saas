<?php

namespace App\Modules\Trade\Services;

use App\Modules\Accounting\Enums\FiscalYearStatus;
use App\Modules\Accounting\Enums\PeriodStatus;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\Period;
use App\Modules\Accounting\Posting\LineRules;
use App\Modules\Accounting\Services\PostingService;
use App\Modules\Accounting\Support\ControlAccounts;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\AttachmentService;
use App\Modules\Trade\Enums\InvoiceStatus;
use App\Modules\Trade\Enums\InvoiceType;
use App\Modules\Trade\Invoices\ItemRules;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Models\InvoiceItem;
use App\Modules\Trade\Models\Partner;
use App\Modules\Trade\Posting\InvoiceEntryBuilder;
use App\Modules\Trade\Support\InvoiceState;
use App\Support\Exceptions\ApiException;
use App\Support\ForeignKeyRace;
use App\Support\InvalidAmount;
use App\Support\Money;
use App\Support\Sequence;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Invoices and returns (docs/packages/PK-07.md section 1). Each write runs in one transaction and takes
 * its locks in decision 94's order: a save the company's row FOR SHARE, the draft and the original of a return in one
 * read FOR UPDATE (V-24, V-25), the year and the period of the date; an approval the same, the period FOR UPDATE, then
 * the number series; a delete the documents alone, as PostingService::deleteDraft (decision 152 (6)).
 * A draft writes nothing to the books; only PostingService does, at approval.
 * A return copies its original (decision 159): only the date, branch, reference, notes, and each line's quantity are its own.
 */
final class InvoiceService
{
    /** What a return has from its original, copied again at approval (V-25). */
    private const COPIED = ['partner_id', 'currency_id', 'exchange_rate', 'prices_include_tax'];

    public function __construct(
        private readonly ItemRules $rules,
        private readonly InvoiceCalculator $calculator,
        private readonly ReturnLines $returns,
        private readonly TenantContext $context,
        private readonly ControlAccounts $control,
        private readonly Sequence $sequence,
        private readonly InvoiceEntryBuilder $entries,
        private readonly PostingService $posting,
        private readonly AttachmentService $attachments,
    ) {}

    /**
     * Saves a new draft, or replaces a draft's head and every line. The totals are InvoiceCalculator's;
     * every total sent is ignored (V-23). A party or a tax deleted meanwhile is refused on its field (ForeignKeyRace).
     *
     * @param  array<string, mixed>  $head  partner_id, invoice_date, due_date, currency_id, exchange_rate, prices_include_tax, branch_id, reference, notes; a return: original_invoice_id, invoice_date, branch_id, reference, notes
     * @param  array<int, array<string, mixed>>  $items  description, account_id, cost_center_id, quantity, unit_price, discount_amount, tax_id; a return: original_item_id, quantity
     */
    public function saveDraft(string $type, array $head, array $items, ?Invoice $draft = null): Invoice
    {
        return ForeignKeyRace::settle(fn () => DB::transaction(function () use ($type, $head, $items, $draft): Invoice {
            $this->lockCompany();
            $kind = InvoiceType::tryFrom($type) ?? throw self::refused('type');
            [$invoice, $original] = self::lockDocuments($draft, $kind->isReturn() ? LineRules::id($head['original_invoice_id'] ?? null) : 0);
            if ($invoice->exists && $invoice->type !== $kind) {
                throw self::refused('type');
            }
            self::checkDate($head['invoice_date'] ?? null, lockPeriod: false);
            if ($kind->isReturn()) {
                $original = self::source($kind, $original, $head);
                $head = [...$head, ...$original->only(self::COPIED), 'due_date' => null];
            }
            $this->checkHead($kind, $head, $invoice);

            $items = array_values($items);
            $copies = $original === null ? null : $this->returns->build($original, $items);
            $items = $copies ?? $items;
            $rates = $copies === null ? $this->rules->check($kind, $head, $items) : array_column($copies, 'tax_rate');
            $currency = Currency::query()->whereKey($head['currency_id'])->firstOrFail(); // ItemRules has checked it; a return has its original's
            $rate = $currency->is_base ? Currency::BASE_RATE : $head['exchange_rate'];
            $include = self::flag($head['prices_include_tax'] ?? false);
            $totals = $copies === null ? $this->totals($items, $rates, $include, $currency, $rate) : $this->calculator->totals($copies, $currency, $rate, self::base());

            $invoice->fill(['type' => $kind, 'partner_id' => $head['partner_id'], 'invoice_date' => $head['invoice_date'],
                'due_date' => $head['due_date'] ?? null, 'currency_id' => $currency->id, 'exchange_rate' => $rate, 'prices_include_tax' => $include,
                'branch_id' => $head['branch_id'] ?? null, 'reference' => ($head['reference'] ?? '') !== '' ? $head['reference'] : null,
                'notes' => $head['notes'] ?? null, 'original_invoice_id' => $original?->id]);
            self::fillTotals($invoice, $totals);
            if (! $invoice->exists) {
                $invoice->created_by = self::userId();
            }
            try {
                $invoice->save();
            } catch (UniqueConstraintViolationException) {
                throw self::refused('reference', 'supplier_reference_taken'); // V-26 raced past the check by another request
            }

            // Every old line goes through its model, so each leaves its own deleted row (R-11).
            $invoice->items()->get()->each(fn (InvoiceItem $item) => $item->delete());
            foreach ($items as $n => $item) {
                $invoice->items()->create(['line_no' => $n + 1, 'description' => $item['description'], 'account_id' => $item['account_id'],
                    'cost_center_id' => $item['cost_center_id'] ?? null, 'quantity' => $item['quantity'], 'unit_price' => $item['unit_price'],
                    'tax_id' => $item['tax_id'] ?? null, 'tax_rate' => $rates[$n], ...$totals->lines[$n]]);
            }

            return $invoice;
        }, PostingService::ATTEMPTS));
    }

    /**
     * Approves a draft (R-04, rules 4.2 to 4.5): its number, its entry through PostingService and its state, and what a
     * return changes on its original, in one transaction, run again whole when a deadlock rolls it back (decision 146).
     * Every attempt reads the draft, its lines and what they name again under its locks, checks them as a save does and
     * copies the tax rates again, so what changed since the save is refused on the invoice's own field, before a number
     * is taken (but a branch switched off, which PostingService refuses after it; the rollback gives the number back).
     * A return is copied from its locked original again, whatever the draft holds. Nothing is written on $draft itself;
     * the approved invoice is returned.
     */
    public function approve(Invoice $draft): Invoice
    {
        return DB::transaction(function () use ($draft): Invoice {
            $this->control->forget($this->context->id()); // another request may have named a control account since this one read them
            $this->lockCompany();
            [$invoice, $original] = self::lockDocuments($draft);
            $date = $invoice->invoice_date->format('Y-m-d');
            $year = self::checkDate($date, lockPeriod: true);

            $lines = $invoice->items()->get();
            $items = array_values($lines->map(fn (InvoiceItem $item) => $item->only(['description', 'account_id', 'cost_center_id', 'quantity', 'unit_price',
                'discount_amount', 'tax_id', 'original_item_id']))->all());
            $copies = null;
            if ($invoice->type->isReturn()) {
                $original = self::source($invoice->type, $original, ['invoice_date' => $date]);
                $invoice->fill($original->only(self::COPIED));
                $items = $copies = $this->returns->build($original, $items, lock: true);
            }
            $rates = $this->rules->check($invoice->type, $invoice->only(['partner_id', 'currency_id', 'exchange_rate']), $items);
            $currency = $invoice->currency()->firstOrFail();
            $totals = $copies === null ? $this->totals($items, $rates, $invoice->prices_include_tax, $currency, $invoice->exchange_rate)
                : $this->calculator->totals($copies, $currency, $invoice->exchange_rate, self::base());
            if (Money::compare($totals->total, '0') <= 0 || Money::compare($totals->baseTotal, '0') <= 0) {
                throw self::refused('items', 'invoice_lines_invalid'); // V-20; an entry worth 0.00 in the base currency holds no total either
            }
            foreach ($lines->values() as $n => $line) {
                $line->fill(['tax_rate' => $rates[$n], ...$totals->lines[$n]])->save(); // a return's line holds all its original's, its rate too
            }

            self::fillTotals($invoice, $totals);
            $invoice->number = $this->sequence->next($invoice->type->series(), $year->name);
            $entry = $this->book($invoice->load(['items.tax', 'partner']));
            self::assertPartyAccount($invoice);
            $invoice->forceFill(['status' => InvoiceStatus::Approved, 'journal_entry_id' => $entry->id, 'approved_by' => self::userId(),
                'approved_at' => now()])->save();
            if ($original !== null) {
                InvoiceState::returned($original, $invoice);
            }

            return $invoice;
        }, PostingService::ATTEMPTS);
    }

    /**
     * The totals of the lines a preview can read (POST /api/v1/invoices/preview): InvoiceCalculator on them,
     * in the base currency when none was readable; a return gives its lines with their amounts (ReturnLines::readable)
     * as `copies`. Writes nothing and takes no lock.
     *
     * @param  array{currency: ?Currency, exchange_rate: string, prices_include_tax: bool, items: list<array<string, mixed>>, copies?: list<array{discount_amount: string, line_subtotal: string, tax_amount: string, line_total: string, ...}>}  $input  each item with its tax_rate
     */
    public function preview(array $input): InvoiceTotals
    {
        $base = self::base();
        $currency = $input['currency'] ?? $base;
        if (isset($input['copies'])) {
            return $this->calculator->totals($input['copies'], $currency, $input['exchange_rate'], $base);
        }
        try {
            return $this->calculator->calculate($input['currency'] === null ? [] : $input['items'], $input['prices_include_tax'], $currency,
                $input['exchange_rate'], $base);
        } catch (InvalidAmount) { // totals past decimal(18,4): no line is read, as the preview never refuses while the user types
            return $this->calculator->calculate([], $input['prices_include_tax'], $currency, $input['exchange_rate'], $base);
        }
    }

    /** Deletes a draft, its items first through their models (decision 148 (7)), its files, then its head. */
    public function deleteDraft(Invoice $draft): void
    {
        DB::transaction(function () use ($draft): void {
            [$invoice] = self::lockDocuments($draft);
            $invoice->items()->get()->each(fn (InvoiceItem $item) => $item->delete());
            $this->attachments->purge($invoice);
            $invoice->delete();
        }, PostingService::ATTEMPTS);
    }

    /** The invoice's entry; what PostingService refuses on the entry as a whole (`lines`) is answered on the invoice's `items`. */
    private function book(Invoice $invoice): JournalEntry
    {
        try {
            return $this->posting->postNew($this->entries->build($invoice));
        } catch (ApiException $e) {
            throw isset($e->errors['lines']) ? new ApiException($e->errorCode, $e->status, ['items' => $e->errors['lines']]) : $e;
        }
    }

    /**
     * The party still names the control account its line was booked on: PartnerService moves it while no booked line names
     * the party (V-17), which another request may have done since this one read it (decision 156 (9)). A locking read, so it
     * sees what is committed, after the lines, whose foreign key already holds the party's row FOR SHARE: no new lock order.
     */
    private static function assertPartyAccount(Invoice $invoice): void
    {
        $account = $invoice->type->isSales() ? 'receivable_account_id' : 'payable_account_id';
        $now = Partner::query()->whereKey($invoice->partner_id)->sharedLock()->firstOrFail();
        if ($now->{$account} !== $invoice->partner->{$account}) {
            throw self::refused('partner_id', 'partner_account_mismatch');
        }
    }

    /**
     * InvoiceCalculator on $items, each at its tax rate of $rates. Lines within decimal(18,4) can still total past it in
     * the invoice's or the base currency: refused with invalid_amount on items (decision 154 (3)), never a 500.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  list<string>  $rates
     */
    private function totals(array $items, array $rates, bool $include, Currency $currency, string $rate): InvoiceTotals
    {
        try {
            return $this->calculator->calculate(array_map(fn (array $item, string $tax) => [...$item, 'tax_rate' => $tax], $items, $rates),
                $include, $currency, $rate, self::base());
        } catch (InvalidAmount) {
            throw self::refused('items', 'invalid_amount');
        }
    }

    private static function base(): Currency
    {
        return Currency::query()->where('is_base', true)->firstOrFail();
    }

    private static function fillTotals(Invoice $invoice, InvoiceTotals $totals): void
    {
        $invoice->forceFill(['subtotal' => $totals->subtotal, 'discount_total' => $totals->discountTotal, 'tax_total' => $totals->taxTotal,
            'total' => $totals->total, 'base_total' => $totals->baseTotal]);
    }

    /**
     * The head's own checks: the branch when sent (active, of the company), V-22, and the reference,
     * read on purchases and their returns (V-26) and refused on sales (database invoices).
     *
     * @param  array<string, mixed>  $head
     */
    private function checkHead(InvoiceType $type, array $head, Invoice $invoice): void
    {
        $branch = $head['branch_id'] ?? null;
        if ($branch !== null && ! Branch::query()->whereKey(LineRules::id($branch))->where('is_active', true)->exists()) {
            throw self::refused('branch_id');
        }

        $due = $head['due_date'] ?? null;
        if ($due !== null && ! self::isDate($due)) {
            throw self::refused('due_date');
        }
        if ($due !== null && $due < $head['invoice_date']) {
            throw self::refused('due_date', 'due_date_before_invoice');
        }

        $reference = $head['reference'] ?? null;
        if ($reference === null || $reference === '') {
            return;
        }
        if ($type->isSales()) {
            throw self::refused('reference', 'validation_failed', 'invoice_reference_purchase');
        }
        if (! is_string($reference) || mb_strlen($reference) > 50) {
            throw self::refused('reference');
        }
        $taken = Invoice::query()->where('type', $type)->where('partner_id', $head['partner_id'] ?? null)->where('reference', $reference)
            ->when($invoice->exists, fn ($q) => $q->whereKeyNot($invoice->id))->exists();
        if ($taken) {
            throw self::refused('reference', 'supplier_reference_taken');
        }
    }

    /**
     * V-12 and R-03 on the invoice date: a year of the company holds it and is open, and so is its period;
     * both read after the draft (decision 94), the year FOR SHARE, the period FOR SHARE for a save and FOR UPDATE for an
     * approval, as PostingService does, so a lock or a close waits for this write. Returns the year.
     */
    private static function checkDate(mixed $date, bool $lockPeriod): FiscalYear
    {
        $year = self::isDate($date) ? FiscalYear::query()->where('start_date', '<=', $date)->where('end_date', '>=', $date)->sharedLock()->first() : null;
        $period = $year === null ? null : Period::query()->where('fiscal_year_id', $year->id)
            ->where('start_date', '<=', $date)->where('end_date', '>=', $date)
            ->when($lockPeriod, fn ($q) => $q->lockForUpdate(), fn ($q) => $q->sharedLock())->first();
        if ($year === null || $period === null) {
            throw self::refused('invoice_date', 'date_outside_fiscal_year');
        }
        if ($year->status !== FiscalYearStatus::Open) {
            throw self::refused('invoice_date', 'year_closed', status: 409);
        }
        if ($period->status !== PeriodStatus::Open) {
            throw self::refused('invoice_date', 'period_locked', status: 409);
        }

        return $year;
    }

    /**
     * The draft (a new one when null) and the original of a return, read again under their locks in one read ordered by id
     * (decision 94). Another request may have approved the draft (document_not_draft) or deleted it (not found). A saved
     * return keeps its original, whatever $original says; null when there is none in the company.
     *
     * @return array{Invoice, ?Invoice}
     */
    private static function lockDocuments(?Invoice $draft, int $original = 0): array
    {
        $original = $draft->original_invoice_id ?? $original;
        $ids = array_values(array_filter([$draft?->id, $original]));
        $found = $ids === [] ? collect() : Invoice::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $invoice = $draft === null ? new Invoice : $found->get($draft->id) ?? throw (new ModelNotFoundException)->setModel(Invoice::class, [$draft->id]);
        if ($invoice->status !== InvoiceStatus::Draft) {
            throw new ApiException('document_not_draft', 409);
        }

        return [$invoice, $found->get($original)];
    }

    /**
     * V-25 on the original of a return: one that can be returned, and the one $head names with its partner and its currency
     * where it names them; the return is not dated before it.
     *
     * @param  array<string, mixed>  $head
     */
    private static function source(InvoiceType $kind, ?Invoice $original, array $head): Invoice
    {
        if ($original === null || ! ReturnLines::accepts($kind, $original)) {
            throw self::refused('original_invoice_id', 'return_source_invalid');
        }
        foreach (['original_invoice_id' => $original->id, 'partner_id' => $original->partner_id, 'currency_id' => $original->currency_id] as $key => $own) {
            if (($head[$key] ?? null) !== null && LineRules::id($head[$key]) !== $own) {
                throw self::refused('original_invoice_id', 'return_source_invalid');
            }
        }
        if ($head['invoice_date'] < $original->invoice_date->format('Y-m-d')) {
            throw self::refused('invoice_date', message: 'return_before_invoice');
        }

        return $original;
    }

    /** Decision 94 (1): a draft waits for a settings save, which may change the base currency, and the other way round. */
    private function lockCompany(): void
    {
        Tenant::query()->sharedLock()->findOrFail($this->context->id(), ['id']);
    }

    /** prices_include_tax as a boolean, 0 or 1 (or their strings); anything else is refused, never read as true. */
    private static function flag(mixed $value): bool
    {
        return match ($value) {
            true, 1, '1' => true,
            false, 0, '0', null => false,
            default => throw self::refused('prices_include_tax'),
        };
    }

    private static function isDate(mixed $date): bool
    {
        return is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}\z/', $date) === 1 && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));
    }

    private static function refused(string $field, string $code = 'validation_failed', ?string $message = null, int $status = 422): ApiException
    {
        return new ApiException($code, $status, [$field => [__('errors.'.($message ?? $code), [], 'ar')]]);
    }

    private static function userId(): int
    {
        $user = Auth::user();

        return $user instanceof User ? $user->id : throw new LogicException('An invoice is written by a signed-in user.');
    }
}
