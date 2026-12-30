<?php

namespace Tests\Unit\Trade\InvoiceServiceDraft;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Models\Period;
use App\Modules\Accounting\Models\Tax;
use App\Modules\Accounting\Services\FiscalYearService;
use App\Modules\Accounting\Services\PeriodLockService;
use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\RegistrationService;
use App\Modules\Trade\Enums\InvoiceStatus;
use App\Modules\Trade\Enums\InvoiceType;
use App\Modules\Trade\Models\CashAccount;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Models\InvoiceItem;
use App\Modules\Trade\Models\Partner;
use App\Modules\Trade\Services\InvoiceService;
use App\Support\Exceptions\ApiException;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\AssertionFailedError;

/*
| InvoiceService::saveDraft and deleteDraft for sales and purchases (docs/packages/PK-07.md section 1,
| PK-07-P3-02): V-20's item rules, V-21, V-22, V-23 (the calculator's totals stored, sent totals
| ignored), V-26, R-03 and V-12 on invoice_date, the line accounts by the invoice's kind (no system
| account, no cash ledger or control account on a purchase), the taxes (active, their account no control
| account or cash ledger, decision 146), V-14 on every account the entry will use (decision 104), a
| reference on purchases only, the branch, and V-24 under the row lock. A draft writes nothing to the books.
| The company: the seeded chart and VAT16, ILS the base, the year 2026, customer C-001, suppliers S-001 and S-002.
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
    Partner::factory()->customer()->create(['code' => 'C-001']);
    Partner::factory()->supplier()->create(['code' => 'S-001']);
    Partner::factory()->supplier()->create(['code' => 'S-002']);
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

function party(string $code): Partner
{
    return Partner::query()->where('code', $code)->firstOrFail();
}

function vat(): Tax
{
    return Tax::query()->where('code', 'VAT16')->firstOrFail();
}

/** A final account of $type, limited to $currency when given. */
function account(string $type, ?string $currency = null): Account
{
    return Account::factory()->create(['type' => $type, 'normal_balance' => in_array($type, ['asset', 'expense'], true) ? 'debit' : 'credit',
        'currency_id' => $currency === null ? null : cur($currency)->id]);
}

function svc(): InvoiceService
{
    return app(InvoiceService::class);
}

/**
 * A sales invoice's head (C-001, ILS, 10/03/2026); a purchase's with $with['partner_id'].
 *
 * @param  array<string, mixed>  $with
 * @return array<string, mixed>
 */
function head(array $with = []): array
{
    return [...['partner_id' => party('C-001')->id, 'invoice_date' => '2026-03-10', 'due_date' => null, 'currency_id' => cur('ILS')->id,
        'exchange_rate' => null, 'prices_include_tax' => false, 'branch_id' => null, 'reference' => null, 'notes' => null], ...$with];
}

/**
 * A purchase's head (S-001).
 *
 * @param  array<string, mixed>  $with
 * @return array<string, mixed>
 */
function buying(array $with = []): array
{
    return head(['partner_id' => party('S-001')->id, ...$with]);
}

/**
 * One line: 1 × 100.00 at VAT16 on $account.
 *
 * @param  array<string, mixed>  $with
 * @return array<string, mixed>
 */
function item(string|int $account, array $with = []): array
{
    return [...['description' => 'بند', 'account_id' => is_int($account) ? $account : acc($account)->id, 'cost_center_id' => null,
        'quantity' => '1', 'unit_price' => '100.00', 'discount_amount' => '0', 'tax_id' => vat()->id], ...$with];
}

/** Expects $fn to throw ApiException $code with $field among its errors; nothing written, nothing booked. */
function refused(callable $fn, string $code, ?string $field, int $status = 422): void
{
    $invoices = Invoice::count();
    $items = InvoiceItem::count();
    $audits = AuditLog::count();
    try {
        $fn();
    } catch (ApiException $e) {
        expect($e->errorCode)->toBe($code)->and($e->status)->toBe($status)
            ->and(Invoice::count())->toBe($invoices)->and(InvoiceItem::count())->toBe($items)->and(AuditLog::count())->toBe($audits);

        if ($field !== null) {
            expect($e->errors)->toHaveKey($field);
        }

        return;
    }
    throw new AssertionFailedError("Expected ApiException {$code}.");
}

it('V-20 refuses no line, quantity 0, price −1 and a discount above the line', function () {
    refused(fn () => svc()->saveDraft('sales', head(), []), 'invoice_lines_invalid', 'items');
    refused(fn () => svc()->saveDraft('sales', head(), [item('4101', ['quantity' => '0'])]), 'invoice_lines_invalid', 'items.0.quantity');
    refused(fn () => svc()->saveDraft('sales', head(), [item('4101'), item('4101', ['unit_price' => '-1'])]), 'invoice_lines_invalid', 'items.1.unit_price');
    refused(fn () => svc()->saveDraft('sales', head(), [item('4101', ['quantity' => '2', 'unit_price' => '50.00', 'discount_amount' => '100.01'])]),
        'invoice_lines_invalid', 'items.0.discount_amount');
    refused(fn () => svc()->saveDraft('sales', head(), [item('4101', ['description' => ''])]), 'validation_failed', 'items.0.description');
    // What is not an amount, or a line too large for decimal(18,4), is named on its field, never a 500.
    refused(fn () => svc()->saveDraft('sales', head(), [item('4101', ['discount_amount' => '1.12345'])]), 'invalid_amount', 'items.0.discount_amount');
    refused(fn () => svc()->saveDraft('sales', head(), [item('4101', ['discount_amount' => 5.0])]), 'invalid_amount', 'items.0.discount_amount');
    refused(fn () => svc()->saveDraft('sales', head(), [item('4101', ['quantity' => 2])]), 'invalid_amount', 'items.0.quantity');
    refused(fn () => svc()->saveDraft('sales', head(), [item('4101', ['quantity' => '1000000', 'unit_price' => '1000000000'])]), 'invalid_amount', 'items.0.quantity');
    // 249 items always fit one entry (a line each, the tax and control lines, a rounding line); 250 are refused.
    refused(fn () => svc()->saveDraft('sales', head(), array_fill(0, 250, item('4101'))), 'invoice_lines_invalid', 'items');
    expect(svc()->saveDraft('sales', head(), array_fill(0, 249, item('4101')))->items()->count())->toBe(249);

    // The whole line as its discount and a price of zero are lines (V-20 refuses a zero total at approval only).
    $draft = svc()->saveDraft('sales', head(), [item('4101', ['discount_amount' => '100.00']), item('4101', ['unit_price' => '0'])]);
    expect($draft->total)->toBe('0.0000')->and($draft->items()->count())->toBe(2);
});

it('V-21 needs an active customer for sales and an active supplier for purchases', function () {
    refused(fn () => svc()->saveDraft('sales', head(['partner_id' => party('S-001')->id]), [item('4101')]), 'partner_kind_mismatch', 'partner_id');
    refused(fn () => svc()->saveDraft('purchase', buying(['partner_id' => party('C-001')->id]), [item('5101')]), 'partner_kind_mismatch', 'partner_id');
    refused(fn () => svc()->saveDraft('sales', head(['partner_id' => 999999]), [item('4101')]), 'validation_failed', 'partner_id'); // no such party, as the form answers

    $customer = party('C-001');
    $customer->forceFill(['is_active' => false])->save();
    refused(fn () => svc()->saveDraft('sales', head(), [item('4101')]), 'partner_kind_mismatch', 'partner_id');

    $purchase = svc()->saveDraft('purchase', buying(), [item('5101')]);
    expect($purchase->type)->toBe(InvoiceType::Purchase)->and($purchase->partner_id)->toBe(party('S-001')->id);
});

it('V-22 refuses a due date before the invoice date', function () {
    refused(fn () => svc()->saveDraft('sales', head(['due_date' => '2026-03-09']), [item('4101')]), 'due_date_before_invoice', 'due_date');

    $draft = svc()->saveDraft('sales', head(['due_date' => '2026-03-10']), [item('4101')]);
    expect($draft->due_date?->format('Y-m-d'))->toBe('2026-03-10');
});

it('V-26 refuses the same supplier number twice and accepts it for another supplier', function () {
    $first = svc()->saveDraft('purchase', buying(['reference' => 'INV-77']), [item('5101')]);

    refused(fn () => svc()->saveDraft('purchase', buying(['reference' => 'INV-77']), [item('5101')]), 'supplier_reference_taken', 'reference');
    $other = svc()->saveDraft('purchase', buying(['partner_id' => party('S-002')->id, 'reference' => 'INV-77']), [item('5101')]);
    // The draft keeps its own number when it is saved again.
    $again = svc()->saveDraft('purchase', buying(['reference' => 'INV-77', 'notes' => 'تعديل']), [item('5101')], $first);

    expect($other->reference)->toBe('INV-77')->and($again->id)->toBe($first->id)->and($again->notes)->toBe('تعديل');

    // No number is stored as none, so two purchases without one never meet on the unique key.
    $blank = svc()->saveDraft('purchase', buying(['reference' => '']), [item('5101')]);
    expect($blank->reference)->toBeNull()->and(svc()->saveDraft('purchase', buying(['reference' => '']), [item('5101')])->reference)->toBeNull();
});

it('V-23 ignores sent totals', function () {
    $draft = svc()->saveDraft('sales', [...head(), 'total' => '1.0000', 'subtotal' => '1.0000', 'base_total' => '1.0000', 'status' => 'approved'],
        [item('4101', ['quantity' => '3', 'unit_price' => '333.33', 'line_total' => '1.0000', 'tax_amount' => '0', 'tax_rate' => '0'])]);

    $draft->refresh();
    $line = $draft->items()->firstOrFail();
    expect($draft->status)->toBe(InvoiceStatus::Draft)->and($draft->number)->toBeNull()
        ->and($draft->subtotal)->toBe('999.9900')->and($draft->discount_total)->toBe('0.0000')
        ->and($draft->tax_total)->toBe('160.0000')->and($draft->total)->toBe('1159.9900')->and($draft->base_total)->toBe('1159.9900')
        ->and($draft->exchange_rate)->toBe('1.00000000')->and($draft->created_by)->toBe(Auth::id())
        ->and($line->line_no)->toBe(1)->and($line->tax_rate)->toBe('16.0000')->and($line->line_subtotal)->toBe('999.9900')
        ->and($line->tax_amount)->toBe('160.0000')->and($line->line_total)->toBe('1159.9900');

    // Tax-inclusive: 116.00 is 100.00 and 16.00; saving again replaces the lines.
    $draft = svc()->saveDraft('sales', head(['prices_include_tax' => true]), [item('4101', ['unit_price' => '116.00'])], $draft);
    refused(fn () => svc()->saveDraft('sales', head(['prices_include_tax' => 'false']), [item('4101')], $draft), 'validation_failed', 'prices_include_tax');
    expect($draft->subtotal)->toBe('100.0000')->and($draft->tax_total)->toBe('16.0000')->and($draft->total)->toBe('116.0000')
        ->and($draft->items()->count())->toBe(1)
        ->and(AuditLog::query()->where('auditable_type', 'invoice_items')->where('event', 'deleted')->count())->toBe(1)
        // A draft books nothing (R-10: only PostingService writes the books, at approval).
        ->and(JournalEntry::count())->toBe(0)->and(JournalLine::count())->toBe(0);
});

it('R-03 refuses a draft dated in a locked period', function () {
    $draft = svc()->saveDraft('sales', head(), [item('4101')]);
    foreach ([1, 2, 3] as $number) {
        app(PeriodLockService::class)->lock(Period::query()->where('number', $number)->firstOrFail(), User::query()->firstOrFail());
    }

    refused(fn () => svc()->saveDraft('sales', head(), [item('4101')]), 'period_locked', 'invoice_date', 409);
    refused(fn () => svc()->saveDraft('sales', head(), [item('4101', ['unit_price' => '50.00'])], $draft), 'period_locked', 'invoice_date', 409);
    expect($draft->fresh()?->total)->toBe('116.0000');
});

it('V-12 refuses a date outside every year', function () {
    refused(fn () => svc()->saveDraft('sales', head(['invoice_date' => '2025-12-31']), [item('4101')]), 'date_outside_fiscal_year', 'invoice_date');
    refused(fn () => svc()->saveDraft('sales', head(['invoice_date' => '2027-01-01']), [item('4101')]), 'date_outside_fiscal_year', 'invoice_date');
});

it('refuses a revenue account on a purchase and an expense account on a sale', function () {
    refused(fn () => svc()->saveDraft('purchase', buying(), [item('4101')]), 'validation_failed', 'items.0.account_id');
    refused(fn () => svc()->saveDraft('sales', head(), [item('5101')]), 'validation_failed', 'items.0.account_id');
    refused(fn () => svc()->saveDraft('sales', head(), [item('1201')]), 'validation_failed', 'items.0.account_id');

    // A purchase takes an expense or an asset account (a fixed asset bought).
    expect(svc()->saveDraft('purchase', buying(), [item('5101'), item('1202')])->items()->count())->toBe(2);
});

it('refuses a cash ledger, a cheque account and a control account on a purchase line', function () {
    $ledger = CashAccount::factory()->create(['currency_id' => cur('ILS')->id])->account_id;
    $control = account('asset');
    Partner::factory()->customer()->create(['receivable_account_id' => $control->id]);

    refused(fn () => svc()->saveDraft('purchase', buying(), [item($ledger)]), 'validation_failed', 'items.0.account_id');
    refused(fn () => svc()->saveDraft('purchase', buying(), [item('1103')]), 'validation_failed', 'items.0.account_id');
    refused(fn () => svc()->saveDraft('purchase', buying(), [item($control->id)]), 'validation_failed', 'items.0.account_id');
    refused(fn () => svc()->saveDraft('purchase', buying(), [item('2101')]), 'validation_failed', 'items.0.account_id');
});

it('refuses a system account on a sales and a purchase line', function () {
    refused(fn () => svc()->saveDraft('sales', head(), [item('4201')]), 'validation_failed', 'items.0.account_id');
    refused(fn () => svc()->saveDraft('purchase', buying(), [item('1105')]), 'validation_failed', 'items.0.account_id');
    refused(fn () => svc()->saveDraft('purchase', buying(), [item('5302')]), 'validation_failed', 'items.0.account_id');
});

it('refuses a group, a switched-off account and a switched-off cost center on a line', function () {
    $off = acc('4102');
    $off->forceFill(['is_active' => false])->save();

    refused(fn () => svc()->saveDraft('sales', head(), [item('41')]), 'account_not_postable', 'items.0.account_id');
    refused(fn () => svc()->saveDraft('sales', head(), [item('4102')]), 'account_inactive', 'items.0.account_id');
    refused(fn () => svc()->saveDraft('sales', head(), [item('4101', ['cost_center_id' => 999999])]), 'cost_center_not_postable', 'items.0.cost_center_id');
    $group = CostCenter::factory()->create(['is_group' => true]);
    $closed = CostCenter::factory()->create(['is_active' => false]);
    refused(fn () => svc()->saveDraft('sales', head(), [item('4101', ['cost_center_id' => $group->id])]), 'cost_center_not_postable', 'items.0.cost_center_id');
    refused(fn () => svc()->saveDraft('sales', head(), [item('4101', ['cost_center_id' => $closed->id])]), 'cost_center_not_postable', 'items.0.cost_center_id');
    $center = CostCenter::factory()->create();
    expect(svc()->saveDraft('sales', head(), [item('4101', ['cost_center_id' => $center->id])])->items()->value('cost_center_id'))->toBe($center->id);
});

it('V-14 refuses a line account, a tax account and a control account limited to another currency', function () {
    $usdRevenue = account('revenue', 'USD');
    $usdTax = Tax::factory()->create(['sales_account_id' => account('liability', 'USD')->id]);
    $usdControl = account('asset', 'USD');
    $usdCustomer = Partner::factory()->customer()->create(['receivable_account_id' => $usdControl->id]);

    refused(fn () => svc()->saveDraft('sales', head(), [item($usdRevenue->id)]), 'line_currency_mismatch', 'items.0.account_id');
    refused(fn () => svc()->saveDraft('sales', head(), [item('4101', ['tax_id' => $usdTax->id])]), 'line_currency_mismatch', 'items.0.tax_id');
    refused(fn () => svc()->saveDraft('sales', head(['partner_id' => $usdCustomer->id]), [item('4101')]), 'line_currency_mismatch', 'partner_id');
    // V-14's rate: a foreign invoice needs one.
    refused(fn () => svc()->saveDraft('sales', head(['currency_id' => cur('USD')->id]), [item('4101')]), 'rate_required', 'exchange_rate');

    // In USD, every one of them is usable.
    $draft = svc()->saveDraft('sales', head(['partner_id' => $usdCustomer->id, 'currency_id' => cur('USD')->id, 'exchange_rate' => '3.7055']),
        [item($usdRevenue->id, ['tax_id' => $usdTax->id])]);
    expect($draft->exchange_rate)->toBe('3.70550000')->and($draft->total)->toBe('116.0000')->and($draft->base_total)->toBe('429.8400');
});

it('refuses a reference on a sales invoice and a switched-off branch', function () {
    refused(fn () => svc()->saveDraft('sales', head(['reference' => 'INV-77']), [item('4101')]), 'validation_failed', 'reference');

    $branch = Branch::query()->firstOrFail();
    $closed = Branch::factory()->create(['is_active' => false]);
    refused(fn () => svc()->saveDraft('sales', head(['branch_id' => $closed->id]), [item('4101')]), 'validation_failed', 'branch_id');
    expect(svc()->saveDraft('sales', head(['branch_id' => $branch->id]), [item('4101')])->branch_id)->toBe($branch->id);
});

it('refuses a switched-off tax', function () {
    $tax = vat();
    $tax->forceFill(['is_active' => false])->save();

    refused(fn () => svc()->saveDraft('sales', head(), [item('4101')]), 'validation_failed', 'items.0.tax_id');
    refused(fn () => svc()->saveDraft('sales', head(), [item('4101', ['tax_id' => 999999])]), 'validation_failed', 'items.0.tax_id');

    // No tax is a line at rate 0.
    $draft = svc()->saveDraft('sales', head(), [item('4101', ['tax_id' => null])]);
    expect($draft->total)->toBe('100.0000')->and($draft->items()->value('tax_rate'))->toBe('0.0000');
});

it('refuses a tax whose account is a control account or a cash ledger', function () {
    $ledger = CashAccount::factory()->create(['currency_id' => cur('ILS')->id])->account_id;
    $onPayables = Tax::factory()->create(['sales_account_id' => acc('2101')->id]);
    $onLedger = Tax::factory()->create(['purchase_account_id' => $ledger]);

    refused(fn () => svc()->saveDraft('sales', head(), [item('4101', ['tax_id' => $onPayables->id])]), 'validation_failed', 'items.0.tax_id');
    refused(fn () => svc()->saveDraft('purchase', buying(), [item('5101', ['tax_id' => $onLedger->id])]), 'validation_failed', 'items.0.tax_id');

    // Each tax is refused only on the kind whose account it is.
    expect(svc()->saveDraft('purchase', buying(), [item('5101', ['tax_id' => $onPayables->id])])->tax_total)->toBe('16.0000');
});

it('V-24 refuses to save or delete an approved invoice', function () {
    $approved = Invoice::factory()->sales()->approved()->create(['partner_id' => party('C-001')->id]);
    refused(fn () => svc()->saveDraft('sales', head(), [item('4101')], $approved), 'document_not_draft', null, 409);
    refused(fn () => svc()->deleteDraft($approved), 'document_not_draft', null, 409);

    // A draft approved by another request after it was read is refused too: the row is read again under its lock.
    $draft = svc()->saveDraft('sales', head(), [item('4101'), item('4102')]);
    svc()->approve(Invoice::query()->findOrFail($draft->id));
    expect($draft->status)->toBe(InvoiceStatus::Draft);
    refused(fn () => svc()->deleteDraft($draft), 'document_not_draft', null, 409);

    // A draft is deleted with its items, each through its model.
    $other = svc()->saveDraft('sales', head(), [item('4101'), item('4102')]);
    svc()->deleteDraft($other);
    expect(Invoice::query()->whereKey($other->id)->exists())->toBeFalse()
        ->and(InvoiceItem::query()->where('invoice_id', $other->id)->exists())->toBeFalse()
        ->and(AuditLog::query()->where('auditable_type', 'invoice_items')->where('event', 'deleted')->count())->toBe(2)
        ->and(AuditLog::query()->where('auditable_type', 'invoices')->where('event', 'deleted')->count())->toBe(1);
});

it('refuses an unknown type, a return with no original, and another type on a saved draft', function () {
    refused(fn () => svc()->saveDraft('quote', head(), [item('4101')]), 'validation_failed', 'type');
    refused(fn () => svc()->saveDraft('sales_return', head(), [item('4101')]), 'return_source_invalid', 'original_invoice_id');
    $sale = svc()->saveDraft('sales', head(), [item('4101')]);
    refused(fn () => svc()->saveDraft('purchase', buying(), [item('5101')], $sale), 'validation_failed', 'type');
});
