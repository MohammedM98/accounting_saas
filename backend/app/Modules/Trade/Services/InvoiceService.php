<?php

namespace App\Modules\Trade\Services;

use App\Modules\Accounting\Enums\FiscalYearStatus;
use App\Modules\Accounting\Enums\PeriodStatus;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\Period;
use App\Modules\Accounting\Posting\LineRules;
use App\Modules\Accounting\Services\PostingService;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Trade\Enums\InvoiceStatus;
use App\Modules\Trade\Enums\InvoiceType;
use App\Modules\Trade\Invoices\ItemRules;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Models\InvoiceItem;
use App\Support\Exceptions\ApiException;
use App\Support\InvalidAmount;
use App\Support\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Invoices and returns (docs/packages/PK-07.md section 1). Each write runs in one transaction and takes
 * its locks in decision 94's order: a save the company's row FOR SHARE, the draft FOR UPDATE (V-24), the
 * year and the period of the date; a delete the draft alone, as PostingService::deleteDraft (decision 152 (6)).
 * A draft writes nothing to the books; only PostingService does, at approval.
 * Built so far: drafts of sales and purchase invoices (PK-07-P3-02) and the preview (PK-07-P3-03); returns come with PK-07-P3-06.
 */
final class InvoiceService
{
    public function __construct(
        private readonly ItemRules $rules,
        private readonly InvoiceCalculator $calculator,
        private readonly TenantContext $context,
    ) {}

    /**
     * Saves a new draft, or replaces a draft's head and every line. The totals are InvoiceCalculator's;
     * every total sent is ignored (V-23).
     *
     * @param  array<string, mixed>  $head  partner_id, invoice_date, due_date, currency_id, exchange_rate, prices_include_tax, branch_id, reference, notes
     * @param  array<int, array<string, mixed>>  $items  description, account_id, cost_center_id, quantity, unit_price, discount_amount, tax_id
     */
    public function saveDraft(string $type, array $head, array $items, ?Invoice $draft = null): Invoice
    {
        return DB::transaction(function () use ($type, $head, $items, $draft): Invoice {
            $this->lockCompany();
            $invoice = $draft === null ? new Invoice : self::lockDraft($draft);
            $kind = InvoiceType::tryFrom($type);
            if (! in_array($kind, [InvoiceType::Sales, InvoiceType::Purchase], true) || ($invoice->exists && $invoice->type !== $kind)) {
                throw self::refused('type');
            }
            self::checkDate($head['invoice_date'] ?? null);
            $this->checkHead($kind, $head, $invoice);
            $rates = $this->rules->check($kind, $head, $items);

            $items = array_values($items);
            $currency = Currency::query()->whereKey($head['currency_id'])->firstOrFail(); // ItemRules has checked it
            $base = Currency::query()->where('is_base', true)->firstOrFail();
            $rate = $currency->is_base ? Currency::BASE_RATE : $head['exchange_rate'];
            $include = self::flag($head['prices_include_tax'] ?? false);
            $totals = $this->calculator->calculate(array_map(fn (array $item, string $rate) => [...$item, 'tax_rate' => $rate], $items, $rates),
                $include, $currency, $rate, $base);

            $invoice->fill(['type' => $kind, 'partner_id' => $head['partner_id'], 'invoice_date' => $head['invoice_date'],
                'due_date' => $head['due_date'] ?? null, 'currency_id' => $currency->id, 'exchange_rate' => $rate, 'prices_include_tax' => $include,
                'branch_id' => $head['branch_id'] ?? null, 'reference' => $kind === InvoiceType::Purchase && ($head['reference'] ?? '') !== '' ? $head['reference'] : null,
                'notes' => $head['notes'] ?? null]);
            $invoice->forceFill(['subtotal' => $totals->subtotal, 'discount_total' => $totals->discountTotal, 'tax_total' => $totals->taxTotal,
                'total' => $totals->total, 'base_total' => $totals->baseTotal]);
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
        }, PostingService::ATTEMPTS);
    }

    /**
     * The totals of the lines a preview can read (POST /api/v1/invoices/preview): InvoiceCalculator on them,
     * in the base currency when none was readable. Writes nothing and takes no lock.
     *
     * @param  array{currency: ?Currency, exchange_rate: string, prices_include_tax: bool, items: list<array<string, mixed>>}  $input  each item with its tax_rate
     */
    public function preview(array $input): InvoiceTotals
    {
        $base = Currency::query()->where('is_base', true)->firstOrFail();
        $currency = $input['currency'] ?? $base;
        try {
            return $this->calculator->calculate($input['currency'] === null ? [] : $input['items'], $input['prices_include_tax'], $currency,
                $input['exchange_rate'], $base);
        } catch (InvalidAmount) { // totals past decimal(18,4): no line is read, as the preview never refuses while the user types
            return $this->calculator->calculate([], $input['prices_include_tax'], $currency, $input['exchange_rate'], $base);
        }
    }

    /** Deletes a draft, its items first through their models (decision 148 (7)), then its head; attachments come with PK-07-P3-07. */
    public function deleteDraft(Invoice $draft): void
    {
        DB::transaction(function () use ($draft): void {
            $invoice = self::lockDraft($draft);
            $invoice->items()->get()->each(fn (InvoiceItem $item) => $item->delete());
            $invoice->delete();
        }, PostingService::ATTEMPTS);
    }

    /**
     * The head's own checks: the branch when sent (active, of the company), V-22, and the reference,
     * read on purchases only (V-26) and refused on sales (database invoices).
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
        if ($type !== InvoiceType::Purchase) {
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
     * both read FOR SHARE after the draft (decision 94), so a lock or a close waits for this save.
     */
    private static function checkDate(mixed $date): void
    {
        $year = self::isDate($date) ? FiscalYear::query()->where('start_date', '<=', $date)->where('end_date', '>=', $date)->sharedLock()->first() : null;
        $period = $year === null ? null : Period::query()->where('fiscal_year_id', $year->id)
            ->where('start_date', '<=', $date)->where('end_date', '>=', $date)->sharedLock()->first();
        if ($year === null || $period === null) {
            throw self::refused('invoice_date', 'date_outside_fiscal_year');
        }
        if ($year->status !== FiscalYearStatus::Open) {
            throw self::refused('invoice_date', 'year_closed', status: 409);
        }
        if ($period->status !== PeriodStatus::Open) {
            throw self::refused('invoice_date', 'period_locked', status: 409);
        }
    }

    /** The draft's row read again under its lock: another request may have approved it (document_not_draft) or deleted it (not found). */
    private static function lockDraft(Invoice $draft): Invoice
    {
        $invoice = Invoice::query()->whereKey($draft->getKey())->lockForUpdate()->firstOrFail();
        if ($invoice->status !== InvoiceStatus::Draft) {
            throw new ApiException('document_not_draft', 409);
        }

        return $invoice;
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
