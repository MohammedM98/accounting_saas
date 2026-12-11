<?php

namespace Tests\Unit\Trade\InvoiceModel;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\Tax;
use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Trade\Enums\InvoiceStatus;
use App\Modules\Trade\Enums\InvoiceType;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Models\InvoiceItem;
use App\Modules\Trade\Models\Partner;
use App\Support\MissingTenant;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| The invoices and invoice_items tables of database section 5 (PK-07-P2-01): company-owned
| (BelongsToTenant, Audited), the four checks of invoices, its three unique keys, the line checks,
| the composite keys (a return's original invoice and line included), the cascade from items to
| their invoice and every other key restrict; the morph map named as the tables, not enforced
| (decision 146 (1)).
*/

uses(RefreshDatabase::class);

afterEach(function () {
    app(TenantContext::class)->clear();
    Auth::forgetGuards();
});

/** Runs $fn as $tenant. */
function asCompany(Tenant $tenant, callable $fn): mixed
{
    return app(TenantContext::class)->run($tenant->id, $fn);
}

/**
 * The rows an invoice of $tenant needs (a customer and supplier, a currency, a user, a final account), made by the factories.
 *
 * @return array{partner: int, currency: int, user: int, account: int}
 */
function parts(Tenant $tenant): array
{
    return asCompany($tenant, fn () => ['partner' => Partner::factory()->both()->create()->id, 'currency' => Currency::factory()->create()->id,
        'user' => User::factory()->create()->id, 'account' => Account::factory()->create(['type' => 'revenue', 'normal_balance' => 'credit'])->id]);
}

/**
 * An invoice row written straight to the table, as only the database stands in its way.
 *
 * @param  array{partner: int, currency: int, user: int, account: int}  $parts
 * @param  array<string, mixed>  $columns
 */
function insertInvoice(int $tenantId, array $parts, array $columns = []): int
{
    return DB::table('invoices')->insertGetId([...['tenant_id' => $tenantId, 'type' => 'sales', 'partner_id' => $parts['partner'],
        'invoice_date' => '2026-03-10', 'currency_id' => $parts['currency'], 'created_by' => $parts['user']], ...$columns]);
}

/**
 * An invoice line row written straight to the table.
 *
 * @param  array{partner: int, currency: int, user: int, account: int}  $parts
 * @param  array<string, mixed>  $columns
 */
function insertItem(int $tenantId, int $invoiceId, array $parts, array $columns = []): int
{
    return DB::table('invoice_items')->insertGetId([...['tenant_id' => $tenantId, 'invoice_id' => $invoiceId, 'line_no' => 1,
        'description' => 'خدمة', 'account_id' => $parts['account'], 'unit_price' => '100', 'line_subtotal' => '100', 'line_total' => '100'], ...$columns]);
}

/**
 * The foreign keys of $table as [columns, table, foreign columns, on delete, on update], sorted.
 *
 * @return array<int, array{string, string, string, string|null, string|null}>
 */
function foreignKeys(string $table): array
{
    return collect(Schema::getForeignKeys($table))->map(fn (array $f) => [implode(',', $f['columns']), $f['foreign_table'],
        implode(',', $f['foreign_columns']), $f['on_delete'], $f['on_update']])->sortBy(0)->values()->all();
}

it('R-08 invoices and items are scoped to the company', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    $theirs = asCompany($b, fn () => Invoice::factory()->sales()->has(InvoiceItem::factory(), 'items')->create());

    asCompany($a, function () use ($a, $theirs) {
        $partner = Partner::factory()->customer()->create();
        $currency = Currency::factory()->create();
        $user = User::factory()->create();
        // tenant_id comes from the company, never from input; created_by is set by the service, never filled.
        $invoice = new Invoice(['type' => InvoiceType::Sales, 'partner_id' => $partner->id, 'invoice_date' => '2026-03-10',
            'due_date' => '2026-04-09', 'currency_id' => $currency->id, 'exchange_rate' => '1', 'tenant_id' => 999, 'created_by' => 999]);
        expect($invoice->created_by)->toBeNull();
        $invoice->created_by = $user->id;
        $invoice->save();
        $item = $invoice->items()->create(['line_no' => 1, 'description' => 'استشارة', 'account_id' => Account::factory()->create()->id,
            'quantity' => '2', 'unit_price' => '50', 'line_subtotal' => '100', 'line_total' => '100', 'tenant_id' => 999]);

        expect(Invoice::pluck('id')->all())->toBe([$invoice->id])
            ->and(InvoiceItem::pluck('id')->all())->toBe([$item->id])
            ->and(Invoice::find($theirs->id))->toBeNull()
            ->and(InvoiceItem::find($theirs->items()->withoutGlobalScopes()->value('id')))->toBeNull()
            ->and([$invoice->tenant_id, $item->tenant_id])->toBe([$a->id, $a->id])
            // A new model reads the database's defaults.
            ->and($invoice->status)->toBe(InvoiceStatus::Draft)
            ->and($invoice->refresh()->status)->toBe(InvoiceStatus::Draft)
            ->and($invoice->type)->toBe(InvoiceType::Sales)
            ->and($invoice->prices_include_tax)->toBeFalse()
            ->and($invoice->total)->toBe('0.0000')
            // The relations.
            ->and($invoice->partner->is($partner))->toBeTrue()
            ->and($invoice->currency->is($currency))->toBeTrue()
            ->and($invoice->items->pluck('id')->all())->toBe([$item->id])
            ->and($item->invoice->is($invoice))->toBeTrue()
            ->and($invoice->originalInvoice)->toBeNull()
            ->and($invoice->journalEntry)->toBeNull();

        // A return names its original and its original's line; the original lists its returns.
        $return = Invoice::factory()->salesReturn($invoice)->create();
        $returnItem = InvoiceItem::factory()->for($return)->create(['original_item_id' => $item->id]);
        expect($invoice->is($return->originalInvoice))->toBeTrue()
            ->and($invoice->returns->pluck('id')->all())->toBe([$return->id])
            ->and($item->is($returnItem->originalItem))->toBeTrue()
            ->and([$return->partner_id, $return->currency_id])->toBe([$partner->id, $currency->id]);

        // An entry is read through journalEntry.
        $entry = JournalEntry::factory()->create();
        DB::table('invoices')->where('id', $invoice->id)->update(['journal_entry_id' => $entry->id]);
        expect($entry->is($invoice->refresh()->journalEntry))->toBeTrue();

        // Audited, invoices and items both.
        expect(AuditLog::where('auditable_type', 'invoices')->where('auditable_id', $invoice->id)->sole()->new_values)
            ->toMatchArray(['type' => 'sales', 'status' => 'draft', 'partner_id' => $partner->id, 'invoice_date' => '2026-03-10'])
            ->and(AuditLog::where('auditable_type', 'invoice_items')->where('auditable_id', $item->id)->sole()->new_values)
            ->toMatchArray(['line_no' => 1, 'quantity' => '2.0000', 'unit_price' => '50.0000']);
    });

    // The morph map: the tables' names, not enforced, so every stored source_type and auditable_type stays the table (decision 146 (1)).
    expect(Relation::getMorphedModel('invoices'))->toBe(Invoice::class)
        ->and(Relation::getMorphedModel('journal_entries'))->toBe(JournalEntry::class)
        ->and((new Invoice)->getMorphClass())->toBe('invoices')
        ->and((new JournalEntry)->getMorphClass())->toBe('journal_entries')
        ->and(Relation::requiresMorphMap())->toBeFalse()
        ->and((new Tax)->getMorphClass())->toBe(Tax::class);

    expect(fn () => Invoice::count())->toThrow(MissingTenant::class)
        ->and(fn () => InvoiceItem::count())->toThrow(MissingTenant::class);
});

it('the database refuses a return without an original and an invoice with one', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    $parts = parts($a);
    $sale = insertInvoice($a->id, $parts);

    expect(fn () => insertInvoice($a->id, $parts, ['type' => 'sales_return']))->toThrow(QueryException::class, 'invoices_return_check')
        ->and(fn () => insertInvoice($a->id, $parts, ['type' => 'purchase_return']))->toThrow(QueryException::class, 'invoices_return_check')
        ->and(fn () => insertInvoice($a->id, $parts, ['type' => 'sales', 'original_invoice_id' => $sale]))->toThrow(QueryException::class, 'invoices_return_check')
        ->and(fn () => insertInvoice($a->id, $parts, ['type' => 'purchase', 'original_invoice_id' => $sale]))->toThrow(QueryException::class, 'invoices_return_check')
        ->and(insertInvoice($a->id, $parts, ['type' => 'sales_return', 'original_invoice_id' => $sale]))->toBeInt()
        // The other two checks: a rate above zero, paid and returned never below zero.
        ->and(fn () => insertInvoice($a->id, $parts, ['exchange_rate' => '0']))->toThrow(QueryException::class, 'invoices_rate_check')
        ->and(fn () => insertInvoice($a->id, $parts, ['paid_amount' => '-0.0001']))->toThrow(QueryException::class, 'invoices_amounts_check')
        ->and(fn () => insertInvoice($a->id, $parts, ['returned_total' => '-0.0001']))->toThrow(QueryException::class, 'invoices_amounts_check')
        ->and(DB::table('invoices')->count())->toBe(2);

    // A return of another company's invoice, and each key to another company's row, are refused by the composite keys.
    $theirs = parts($b);
    $theirSale = insertInvoice($b->id, $theirs);
    $theirEntry = asCompany($b, fn () => JournalEntry::factory()->create()->id);
    foreach ([['type' => 'sales_return', 'original_invoice_id' => $theirSale], ['partner_id' => $theirs['partner']], ['currency_id' => $theirs['currency']],
        ['created_by' => $theirs['user']], ['approved_by' => $theirs['user']], ['journal_entry_id' => $theirEntry],
        ['branch_id' => DB::table('branches')->insertGetId(['tenant_id' => $b->id, 'code' => 'B9', 'name' => 'فرع'])]] as $columns) {
        expect(fn () => insertInvoice($a->id, $parts, $columns))->toThrow(QueryException::class, 'foreign key constraint');
    }
    expect(DB::table('invoices')->where('tenant_id', $a->id)->count())->toBe(2);

    // An original with a return cannot be deleted under it.
    expect(fn () => DB::table('invoices')->where('id', $sale)->delete())->toThrow(QueryException::class, 'foreign key constraint');

    expect(foreignKeys('invoices'))->toBe([
        ['tenant_id', 'tenants', 'id', 'restrict', 'restrict'],
        ['tenant_id,approved_by', 'users', 'tenant_id,id', 'restrict', 'restrict'],
        ['tenant_id,branch_id', 'branches', 'tenant_id,id', 'restrict', 'restrict'],
        ['tenant_id,created_by', 'users', 'tenant_id,id', 'restrict', 'restrict'],
        ['tenant_id,currency_id', 'currencies', 'tenant_id,id', 'restrict', 'restrict'],
        ['tenant_id,journal_entry_id', 'journal_entries', 'tenant_id,id', 'restrict', 'restrict'],
        ['tenant_id,original_invoice_id', 'invoices', 'tenant_id,id', 'restrict', 'restrict'],
        ['tenant_id,partner_id', 'partners', 'tenant_id,id', 'restrict', 'restrict'],
    ])->and(collect(Schema::getColumns('invoices'))->map(fn (array $c) => [$c['name'], $c['type'], $c['nullable'], $c['default']])->all())->toBe([
        ['id', 'bigint unsigned', false, null], ['tenant_id', 'bigint unsigned', false, null], ['branch_id', 'bigint unsigned', true, null],
        ['type', 'varchar(20)', false, null], ['number', 'varchar(30)', true, null], ['status', 'varchar(20)', false, 'draft'],
        ['partner_id', 'bigint unsigned', false, null], ['invoice_date', 'date', false, null], ['due_date', 'date', true, null],
        ['currency_id', 'bigint unsigned', false, null], ['exchange_rate', 'decimal(18,8)', false, '1.00000000'],
        ['prices_include_tax', 'tinyint(1)', false, '0'], ['original_invoice_id', 'bigint unsigned', true, null],
        ['reference', 'varchar(50)', true, null], ['notes', 'text', true, null],
        ['subtotal', 'decimal(18,4)', false, '0.0000'], ['discount_total', 'decimal(18,4)', false, '0.0000'],
        ['tax_total', 'decimal(18,4)', false, '0.0000'], ['total', 'decimal(18,4)', false, '0.0000'],
        ['paid_amount', 'decimal(18,4)', false, '0.0000'], ['returned_total', 'decimal(18,4)', false, '0.0000'],
        ['base_total', 'decimal(18,4)', false, '0.0000'], ['journal_entry_id', 'bigint unsigned', true, null],
        ['created_by', 'bigint unsigned', false, null], ['approved_by', 'bigint unsigned', true, null],
        ['approved_at', 'timestamp', true, null], ['created_at', 'timestamp', true, null], ['updated_at', 'timestamp', true, null],
    ]);
});

it('the database refuses a due date before the invoice date', function () {
    $a = Tenant::factory()->create();
    $parts = parts($a);

    expect(fn () => insertInvoice($a->id, $parts, ['due_date' => '2026-03-09']))->toThrow(QueryException::class, 'invoices_due_date_check')
        ->and(insertInvoice($a->id, $parts, ['due_date' => '2026-03-10']))->toBeInt()
        ->and(insertInvoice($a->id, $parts, ['due_date' => null]))->toBeInt()
        ->and(DB::table('invoices')->count())->toBe(2);
});

it('the database refuses a second supplier reference for one supplier and type', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    $parts = parts($a);
    $other = asCompany($a, fn () => Partner::factory()->supplier()->create()->id);
    insertInvoice($a->id, $parts, ['type' => 'purchase', 'reference' => 'F-889']);

    expect(fn () => insertInvoice($a->id, $parts, ['type' => 'purchase', 'reference' => 'F-889']))->toThrow(UniqueConstraintViolationException::class)
        // Another supplier, another type, another company, and no reference at all are each saved.
        ->and(insertInvoice($a->id, $parts, ['type' => 'purchase', 'reference' => 'F-889', 'partner_id' => $other]))->toBeInt()
        ->and(insertInvoice($a->id, $parts, ['type' => 'purchase_return', 'reference' => 'F-889', 'original_invoice_id' => DB::table('invoices')->min('id')]))->toBeInt()
        ->and(insertInvoice($b->id, parts($b), ['type' => 'purchase', 'reference' => 'F-889']))->toBeInt()
        ->and(insertInvoice($a->id, $parts, ['type' => 'purchase']))->toBeInt()
        ->and(insertInvoice($a->id, $parts, ['type' => 'purchase']))->toBeInt();

    // The two other unique keys: a number once per type, an entry once.
    insertInvoice($a->id, $parts, ['number' => 'SI-2026-00001', 'status' => 'approved']);
    $entry = asCompany($a, fn () => JournalEntry::factory()->create()->id);
    insertInvoice($a->id, $parts, ['journal_entry_id' => $entry]);
    expect(fn () => insertInvoice($a->id, $parts, ['number' => 'SI-2026-00001']))->toThrow(UniqueConstraintViolationException::class)
        ->and(insertInvoice($a->id, $parts, ['type' => 'purchase', 'number' => 'SI-2026-00001']))->toBeInt()
        ->and(fn () => insertInvoice($a->id, $parts, ['journal_entry_id' => $entry]))->toThrow(UniqueConstraintViolationException::class)
        ->and(collect(Schema::getIndexes('invoices'))->map(fn (array $i) => [implode(',', $i['columns']), $i['unique']])->sortBy(0)->values()->all())->toBe([
            ['id', true], ['tenant_id,approved_by', false], ['tenant_id,branch_id', false], ['tenant_id,created_by', false],
            ['tenant_id,currency_id', false], ['tenant_id,due_date', false], ['tenant_id,id', true], ['tenant_id,invoice_date', false],
            ['tenant_id,journal_entry_id', true], ['tenant_id,original_invoice_id', false], ['tenant_id,partner_id,status', false],
            ['tenant_id,type,number', true], ['tenant_id,type,partner_id,reference', true],
        ]);
});

it('the database refuses quantity 0 and a negative price', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    $parts = parts($a);
    $invoice = insertInvoice($a->id, $parts);

    expect(fn () => insertItem($a->id, $invoice, $parts, ['quantity' => '0']))->toThrow(QueryException::class, 'invoice_items_quantity_check')
        ->and(fn () => insertItem($a->id, $invoice, $parts, ['quantity' => '-1']))->toThrow(QueryException::class, 'invoice_items_quantity_check')
        ->and(fn () => insertItem($a->id, $invoice, $parts, ['unit_price' => '-0.0001']))->toThrow(QueryException::class, 'invoice_items_price_check')
        ->and(fn () => insertItem($a->id, $invoice, $parts, ['discount_amount' => '-0.0001']))->toThrow(QueryException::class, 'invoice_items_discount_check')
        ->and(insertItem($a->id, $invoice, $parts, ['quantity' => '0.0001', 'unit_price' => '0']))->toBeInt()
        // One line number per invoice.
        ->and(fn () => insertItem($a->id, $invoice, $parts))->toThrow(UniqueConstraintViolationException::class)
        ->and(DB::table('invoice_items')->count())->toBe(1);

    // Each key to another company's row is refused.
    $theirs = parts($b);
    $theirInvoice = insertInvoice($b->id, $theirs);
    $theirItem = insertItem($b->id, $theirInvoice, $theirs);
    [$theirCenter, $theirTax] = asCompany($b, fn () => [
        DB::table('cost_centers')->insertGetId(['tenant_id' => $b->id, 'code' => '11', 'name' => 'مركز']),
        Tax::factory()->create()->id,
    ]);
    foreach ([['invoice_id' => $theirInvoice], ['account_id' => $theirs['account']], ['cost_center_id' => $theirCenter], ['tax_id' => $theirTax],
        ['original_item_id' => $theirItem]] as $n => $columns) {
        expect(fn () => insertItem($a->id, $invoice, $parts, [...$columns, 'line_no' => $n + 2]))->toThrow(QueryException::class, 'foreign key constraint');
    }

    expect(foreignKeys('invoice_items'))->toBe([
        ['tenant_id', 'tenants', 'id', 'restrict', 'restrict'],
        ['tenant_id,account_id', 'accounts', 'tenant_id,id', 'restrict', 'restrict'],
        ['tenant_id,cost_center_id', 'cost_centers', 'tenant_id,id', 'restrict', 'restrict'],
        ['tenant_id,invoice_id', 'invoices', 'tenant_id,id', 'cascade', 'restrict'],
        ['tenant_id,original_item_id', 'invoice_items', 'tenant_id,id', 'restrict', 'restrict'],
        ['tenant_id,tax_id', 'taxes', 'tenant_id,id', 'restrict', 'restrict'],
    ])->and(collect(Schema::getColumns('invoice_items'))->map(fn (array $c) => [$c['name'], $c['type'], $c['nullable'], $c['default']])->all())->toBe([
        ['id', 'bigint unsigned', false, null], ['tenant_id', 'bigint unsigned', false, null], ['invoice_id', 'bigint unsigned', false, null],
        ['line_no', 'smallint unsigned', false, null], ['description', 'varchar(255)', false, null], ['account_id', 'bigint unsigned', false, null],
        ['cost_center_id', 'bigint unsigned', true, null], ['original_item_id', 'bigint unsigned', true, null],
        ['quantity', 'decimal(18,4)', false, '1.0000'], ['unit_price', 'decimal(18,4)', false, null],
        ['discount_amount', 'decimal(18,4)', false, '0.0000'], ['tax_id', 'bigint unsigned', true, null], ['tax_rate', 'decimal(7,4)', false, '0.0000'],
        ['line_subtotal', 'decimal(18,4)', false, null], ['tax_amount', 'decimal(18,4)', false, '0.0000'], ['line_total', 'decimal(18,4)', false, null],
        ['created_at', 'timestamp', true, null], ['updated_at', 'timestamp', true, null],
    ])->and(collect(Schema::getIndexes('invoice_items'))->map(fn (array $i) => [implode(',', $i['columns']), $i['unique']])->sortBy(0)->values()->all())->toBe([
        ['id', true], ['tenant_id,account_id', false], ['tenant_id,cost_center_id', false], ['tenant_id,id', true],
        ['tenant_id,invoice_id,line_no', true], ['tenant_id,original_item_id', false], ['tenant_id,tax_id', false],
    ]);
});

it('deleting a draft deletes its items', function () {
    $a = Tenant::factory()->create();

    asCompany($a, function () {
        $draft = Invoice::factory()->sales()->has(InvoiceItem::factory()->count(2), 'items')->create();
        $kept = Invoice::factory()->purchase()->has(InvoiceItem::factory(), 'items')->create();
        $draft->delete();

        expect(Invoice::pluck('id')->all())->toBe([$kept->id])
            ->and(InvoiceItem::pluck('invoice_id')->all())->toBe([$kept->id])
            ->and(AuditLog::where('auditable_type', 'invoices')->where('event', 'deleted')->sole()->auditable_id)->toBe($draft->id);

        // A line a return names keeps its original line, and so its invoice, from being deleted.
        $return = Invoice::factory()->purchaseReturn($kept)->create();
        InvoiceItem::factory()->for($return)->create(['original_item_id' => $kept->items()->value('id')]);
        expect(fn () => $kept->delete())->toThrow(QueryException::class, 'foreign key constraint')
            ->and(Invoice::count())->toBe(2);
    });
});

it('money, quantity and rate cast to strings', function () {
    $a = Tenant::factory()->create();

    asCompany($a, function () {
        $invoice = Invoice::factory()->sales()->create(['exchange_rate' => '3.7055', 'subtotal' => '999.99', 'discount_total' => '0',
            'tax_total' => '160', 'total' => '1159.99', 'paid_amount' => '0', 'returned_total' => '0', 'base_total' => '4298.34']);
        $item = InvoiceItem::factory()->for($invoice)->create(['quantity' => '3', 'unit_price' => '333.33', 'discount_amount' => '0',
            'tax_rate' => '16', 'line_subtotal' => '999.99', 'tax_amount' => '160', 'line_total' => '1159.99']);

        foreach ([$invoice, $invoice->refresh()] as $read) {
            expect($read->only(['exchange_rate', 'subtotal', 'discount_total', 'tax_total', 'total', 'paid_amount', 'returned_total', 'base_total']))->toBe([
                'exchange_rate' => '3.70550000', 'subtotal' => '999.9900', 'discount_total' => '0.0000', 'tax_total' => '160.0000',
                'total' => '1159.9900', 'paid_amount' => '0.0000', 'returned_total' => '0.0000', 'base_total' => '4298.3400',
            ]);
        }
        foreach ([$item, $item->refresh()] as $read) {
            expect($read->only(['quantity', 'unit_price', 'discount_amount', 'tax_rate', 'line_subtotal', 'tax_amount', 'line_total']))->toBe([
                'quantity' => '3.0000', 'unit_price' => '333.3300', 'discount_amount' => '0.0000', 'tax_rate' => '16.0000',
                'line_subtotal' => '999.9900', 'tax_amount' => '160.0000', 'line_total' => '1159.9900',
            ]);
        }

        // A float is refused for money and quantity (R-09).
        expect(fn () => Invoice::factory()->create(['total' => 1.5]))->toThrow(\InvalidArgumentException::class, 'Not an amount')
            ->and(fn () => InvoiceItem::factory()->for($invoice)->create(['quantity' => 1.5]))->toThrow(\InvalidArgumentException::class, 'Not an amount');

        // Each type's factory gives that type, its kind of party and, for a return, its original's party and currency.
        $types = fn (Invoice $i) => [$i->type, $i->status, $i->original_invoice_id !== null, $i->partner->is_customer, $i->partner->is_supplier];
        $purchase = Invoice::factory()->purchase()->create();
        expect($types(Invoice::factory()->sales()->create()))->toBe([InvoiceType::Sales, InvoiceStatus::Draft, false, true, false])
            ->and($types($purchase))->toBe([InvoiceType::Purchase, InvoiceStatus::Draft, false, false, true])
            ->and($types(Invoice::factory()->salesReturn()->create()))->toBe([InvoiceType::SalesReturn, InvoiceStatus::Draft, true, true, false])
            ->and($types(Invoice::factory()->purchaseReturn($purchase)->create()))->toBe([InvoiceType::PurchaseReturn, InvoiceStatus::Draft, true, false, true])
            ->and(Invoice::factory()->salesReturn()->create()->originalInvoice?->type)->toBe(InvoiceType::Sales);
    });
});
