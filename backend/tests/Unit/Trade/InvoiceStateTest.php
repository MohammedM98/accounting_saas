<?php

namespace Tests\Unit\Trade\InvoiceState;

use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Models\Partner;
use App\Modules\Trade\Support\InvoiceState;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Support\Books;

/*
| InvoiceState (rules 4.15, PK-07-P3-06): the state of a booked invoice from its total, paid_amount and
| returned_total, the four rows in their order.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Books::company();
});

afterEach(fn () => app(TenantContext::class)->clear());

it('gives the state of rules 4.15 in its order', function (string $paid, string $returned, string $state, string $from) {
    $invoice = Invoice::factory()->create();
    // A total on a draft only, so no book is asked to answer it (invariant 3); the state is calculated on the model.
    $invoice->forceFill(['total' => '100', 'paid_amount' => $paid, 'returned_total' => $returned])->save();
    $invoice->setRawAttributes(['status' => $from] + $invoice->getAttributes(), sync: true);
    Invoice::saving(fn () => false); // nothing is stored: the state alone is asked

    InvoiceState::recalculate($invoice);

    expect($invoice->status->value)->toBe($state);
})->with([
    'returned in full, unpaid' => ['0', '100', 'cancelled', 'approved'],
    'returned in full, paid in full' => ['100', '100', 'cancelled', 'paid'],
    'returned in full, paid in part' => ['0.01', '100', 'cancelled', 'partially_paid'],
    'paid in full' => ['100', '0', 'paid', 'partially_paid'],
    'paid and returned make the total' => ['60', '40', 'paid', 'partially_paid'],
    'paid and returned pass the total' => ['60', '99.99', 'paid', 'partially_paid'],
    'paid in part' => ['0.01', '0', 'partially_paid', 'approved'],
    'paid in part and returned in part' => ['10', '89.99', 'partially_paid', 'approved'],
    'returned in part only' => ['0', '99.99', 'approved', 'approved'],
    'a released payment' => ['0', '0', 'approved', 'paid'],
]);

it('returned() adds the return to its original and recalculates, one saved change', function () {
    $sale = Books::invoices()->approve(Books::invoice('sales', Partner::factory()->customer()->create(), [Books::item('4101', '100.00')]));
    $return = new Invoice;
    $return->forceFill(['total' => '40.0000']);

    InvoiceState::returned($sale, $return);
    expect($sale->fresh()?->only(['returned_total']))->toBe(['returned_total' => '40.0000'])->and($sale->fresh()?->status->value)->toBe('approved');

    $return->forceFill(['total' => '60.0000']);
    InvoiceState::returned($sale, $return);
    expect($sale->fresh()?->only(['returned_total']))->toBe(['returned_total' => '100.0000'])->and($sale->fresh()?->status->value)->toBe('cancelled');
});
