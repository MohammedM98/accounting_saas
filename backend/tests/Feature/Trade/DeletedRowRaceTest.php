<?php

namespace Tests\Feature\Trade\DeletedRowRace;

use App\Modules\Accounting\Models\Tax;
use App\Modules\Core\Models\User;
use App\Modules\Trade\Models\Partner;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Books;
use Tests\Support\Probe;
use Tests\Support\StarterPlan;

use function Pest\Laravel\actingAs;

/*
| BE-FX-12, decision 168: an invoice or an entry saved on a party or a tax while a real process (accounting:probe delete-partner
| or delete-tax) deletes it. The row gone first and the transaction open 1,500 ms more: the save waits, finds it gone and
| refuses it on its own field, as a moment later. The save first, between the delete's check of the history and the delete:
| the delete is refused. Each used to answer the foreign key's 500. An account and a cost center are deleted under the company's
| row FOR UPDATE, so no save is under way beside them.
| The probe must see committed rows, so this file truncates instead of using RefreshDatabase's transaction, and empties
| the tables again after each test.
*/

uses(DatabaseTruncation::class);

beforeEach(function () {
    Notification::fake();
    StarterPlan::restore(); // DatabaseTruncation emptied plans too (decision 96)
    Books::company();
    Partner::factory()->customer()->create(['code' => 'C-1']);
    Partner::factory()->customer()->create(['code' => 'C-2']);
    $vat = Tax::query()->where('code', 'VAT16')->sole();
    Tax::query()->create(['code' => 'VAT5', 'name' => 'VAT5', 'rate' => '5', ...$vat->only(['sales_account_id', 'purchase_account_id'])]);
});

afterEach(function () {
    app(TenantContext::class)->clear();
    Schema::withoutForeignKeyConstraints(function () {
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            if ($table !== 'migrations') {
                DB::table($table)->truncate();
            }
        }
    });
    StarterPlan::restore(); // every database has the registration plan (decision 96)
});

/**
 * @param  array<string, mixed>  $item
 * @return array<string, mixed> SaveInvoiceRequest's body: a sales invoice of the party $party, one line with $item
 */
function invoice(string $party, array $item = []): array
{
    return ['type' => 'sales', 'partner_id' => Partner::query()->where('code', $party)->value('id'), 'invoice_date' => '2026-03-10',
        'currency_id' => Books::cur('ILS')->id, 'items' => [Books::item('4101', '5.00', $item)]];
}

/**
 * @param  array<string, mixed>  $line
 * @return array<string, mixed> SaveJournalEntryRequest's body, $line on its first line
 */
function entry(string $account, array $line): array
{
    return [...Books::head(), 'lines' => [Books::line($account, '5.00', '0', $line), Books::line('3101', '0', '5.00')]];
}

it('a draft saved on a row while it is deleted is refused on its field, as a moment later', function (string $action, string $code, callable $request) {
    [$method, $uri, $body, $field] = $request();
    $owner = User::query()->orderBy('id')->firstOrFail();
    $rows = fn () => [DB::table('invoices')->count(), DB::table('journal_entries')->count()];
    $before = $rows();
    Auth::forgetGuards();
    $answers = [];

    [$deleted, $waited] = Probe::beside($action, [$code], function () use ($owner, $method, $uri, $body, &$answers) {
        $answers[] = actingAs($owner, 'web')->json($method, "/api/v1/{$uri}", $body);
    });

    $answers[0]->assertUnprocessable()->assertJsonPath('code', 'validation_failed');
    expect(array_keys($answers[0]->json('errors')))->toBe([$field])->and($deleted)->toBe("deleted {$code}")
        ->and($waited)->toBeGreaterThan(200)->and($rows())->toBe($before);
    app(TenantContext::class)->set((int) $owner->tenant_id); // the request left no company behind
})->with([
    'a new invoice, its party' => ['delete-partner', 'C-1', fn () => ['POST', 'invoices', invoice('C-1'), 'partner_id']],
    'a saved invoice moved to the party' => ['delete-partner', 'C-1', fn () => ['PUT', 'invoices/'.Books::invoice('sales',
        Partner::query()->where('code', 'C-2')->sole(), [Books::item('4101', '5.00')])->id, invoice('C-1'), 'partner_id']],
    'an entry\'s line, its party' => ['delete-partner', 'C-1', fn () => ['POST', 'journal-entries',
        entry('1102', ['partner_id' => Partner::query()->where('code', 'C-1')->value('id')]), 'lines.0.partner_id']],
    'an invoice\'s line, its tax' => ['delete-tax', 'VAT5', fn () => ['POST', 'invoices',
        invoice('C-1', ['tax_id' => Tax::query()->where('code', 'VAT5')->value('id')]), 'items.0.tax_id']],
]);

it('the delete of a row named by a draft saved after its check is refused with has_history', function (string $action, string $code, callable $request) {
    [$method, $uri, $body] = $request();
    $owner = User::query()->orderBy('id')->firstOrFail();
    Auth::forgetGuards();
    $answers = [];

    [$deleted] = Probe::beside($action, [$code, '--guarded'], function () use ($owner, $method, $uri, $body, &$answers) {
        $answers[] = actingAs($owner, 'web')->json($method, "/api/v1/{$uri}", $body);
    });

    $answers[0]->assertCreated();
    expect($deleted)->toBe('refused has_history');
    app(TenantContext::class)->set((int) $owner->tenant_id); // the request left no company behind
})->with([
    'a party' => ['delete-partner', 'C-1', fn () => ['POST', 'invoices', invoice('C-1')]],
    'a tax' => ['delete-tax', 'VAT5', fn () => ['POST', 'invoices', invoice('C-1', ['tax_id' => Tax::query()->where('code', 'VAT5')->value('id')])]],
]);
