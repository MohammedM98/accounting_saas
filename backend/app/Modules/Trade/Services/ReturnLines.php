<?php

namespace App\Modules\Trade\Services;

use App\Modules\Accounting\Posting\LineRules;
use App\Modules\Trade\Enums\InvoiceStatus;
use App\Modules\Trade\Enums\InvoiceType;
use App\Modules\Trade\Invoices\ItemRules;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Models\InvoiceItem;
use App\Support\Money;

/**
 * V-25: what a return takes from its original invoice (decision 159). Of each line the client names the original's line
 * and a quantity; the rest is the original's. The gross, the discount and the tax are each what all returns up to this
 * one take of the line, rounded, less what its approved returns took, so the last one takes exactly what is left.
 *
 * @phpstan-type Taken array{quantity: string, discount_amount: string, line_subtotal: string, tax_amount: string}
 * @phpstan-type ReturnLine array{original_item_id: int, description: string, account_id: int, cost_center_id: int|null, quantity: string, unit_price: string, tax_id: int|null, tax_rate: string, discount_amount: string, line_subtotal: string, tax_amount: string, line_total: string}
 */
final class ReturnLines
{
    private const NOTHING = ['quantity' => '0.0000', 'discount_amount' => '0.0000', 'line_subtotal' => '0.0000', 'tax_amount' => '0.0000'];

    /** $original can be returned by a $kind: a booked invoice of the same side, not cancelled. */
    public static function accepts(InvoiceType $kind, ?Invoice $original): bool
    {
        return $original !== null && $original->isBooked() && $kind->isReturn() && $kind->isSales() === $original->type->isSales();
    }

    /**
     * The return's lines, in the order sent; throws ApiException (422) naming every refused field.
     *
     * @param  list<array<string, mixed>>  $items  original_item_id, quantity
     * @param  bool  $lock  read the approved returns as committed now, not as this transaction's snapshot has them: at approval, under the original's lock
     * @return list<ReturnLine>
     */
    public function build(Invoice $original, array $items, bool $lock = false): array
    {
        if ($items === [] || count($items) > ItemRules::MAX_LINES) {
            throw ItemRules::refusal(['items' => ['invoice_lines_invalid', 'invoice_lines_invalid']]);
        }
        [$lines, $errors] = self::lines($original, $items, self::taken($original, $lock));

        return $errors === [] ? array_values($lines) : throw ItemRules::refusal($errors);
    }

    /**
     * The amounts of the lines a preview can read, by line_no (their place in $items, from 1), each with what is left of its line.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array<int, array{tax_rate: string, discount_amount: string, line_subtotal: string, tax_amount: string, line_total: string, returnable_quantity: string}>
     */
    public function readable(Invoice $original, array $items): array
    {
        $taken = self::taken($original);
        $left = self::left($original, $taken);
        $readable = [];
        foreach (self::lines($original, $items, $taken)[0] as $n => $line) {
            $readable[$n + 1] = ['tax_rate' => $line['tax_rate'], 'discount_amount' => $line['discount_amount'], 'line_subtotal' => $line['line_subtotal'],
                'tax_amount' => $line['tax_amount'], 'line_total' => $line['line_total'], 'returnable_quantity' => $left[$line['original_item_id']]];
        }

        return $readable;
    }

    /**
     * The quantity of each line of $original on no approved return yet, by line id.
     *
     * @return array<int, string>
     */
    public function returnable(Invoice $original): array
    {
        return self::left($original, self::taken($original));
    }

    /**
     * @param  array<int, Taken>  $taken
     * @return array<int, string>
     */
    private static function left(Invoice $original, array $taken): array
    {
        return $original->loadMissing('items')->items->mapWithKeys(fn (InvoiceItem $item) => [$item->id => Money::sub($item->quantity,
            ($taken[$item->id] ?? self::NOTHING)['quantity'])])->all();
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array<int, Taken>  $taken
     * @return array{array<int, ReturnLine>, array<string, array{string, string}>} the lines read, by position, and the errors of the others
     */
    private static function lines(Invoice $original, array $items, array $taken): array
    {
        $sold = $original->loadMissing('items')->items->keyBy('id');
        $places = $original->loadMissing('currency')->currency->decimal_places;
        $lines = $errors = [];
        foreach ($items as $n => $item) {
            $line = $sold->get(LineRules::id($item['original_item_id'] ?? null));
            if ($line === null) {
                $errors["items.{$n}.original_item_id"] = ['return_source_invalid', 'return_source_invalid'];

                continue;
            }
            $before = $taken[$line->id] ?? self::NOTHING;
            $quantity = $item['quantity'] ?? null;
            $code = match (true) {
                ! is_string($quantity) || preg_match(Money::AMOUNT, $quantity) !== 1 => 'invalid_amount',
                Money::compare($quantity, '0') <= 0 => 'invoice_lines_invalid',
                Money::compare($quantity, Money::sub($line->quantity, $before['quantity'])) > 0 => 'return_quantity_exceeded',
                default => null,
            };
            if ($code !== null) {
                $errors["items.{$n}.quantity"] = [$code, $code];

                continue;
            }
            /** @var string $quantity */
            $after = self::upTo($line, Money::add($before['quantity'], $quantity), $before['line_subtotal'], $original->prices_include_tax, $places);
            $net = Money::sub($after['line_subtotal'], $before['line_subtotal']);
            $tax = Money::sub($after['tax_amount'], $before['tax_amount']);
            $lines[$n] = ['original_item_id' => $line->id, 'description' => $line->description, 'account_id' => $line->account_id,
                'cost_center_id' => $line->cost_center_id, 'quantity' => Money::format($quantity), 'unit_price' => $line->unit_price, 'tax_id' => $line->tax_id,
                'tax_rate' => $line->tax_rate, 'discount_amount' => Money::sub($after['discount_amount'], $before['discount_amount']), 'line_subtotal' => $net, 'tax_amount' => $tax, 'line_total' => Money::add($net, $tax)];
            $taken[$line->id] = $after; // one line named twice counts twice
        }

        return [$lines, $errors];
    }

    /**
     * What the first $quantity of $line are worth together: the net never below $least, what is taken of it already, nor
     * above the line's (a quantity worth less than a cent would otherwise give a cent below zero).
     *
     * @return Taken
     */
    private static function upTo(InvoiceItem $line, string $quantity, string $least, bool $includesTax, int $places): array
    {
        $discount = Money::share($line->discount_amount, $quantity, $line->quantity, $places);
        $tax = Money::share($line->tax_amount, $quantity, $line->quantity, $places);
        $net = Money::sub(Money::mul($line->unit_price, $quantity, $places), $discount);
        $net = $includesTax ? Money::sub($net, $tax) : $net;
        $net = match (true) {
            Money::compare($net, $least) < 0 => $least,
            Money::compare($net, $line->line_subtotal) > 0 => $line->line_subtotal,
            default => $net,
        };

        return ['quantity' => $quantity, 'discount_amount' => $discount, 'line_subtotal' => $net, 'tax_amount' => $tax];
    }

    /**
     * What the approved returns of $original took, by its line's id. A return past draft counts; none is ever cancelled.
     *
     * @return array<int, Taken>
     */
    private static function taken(Invoice $original, bool $lock = false): array
    {
        $returns = Invoice::query()->where('original_invoice_id', $original->id)->where('status', '!=', InvoiceStatus::Draft->value)
            ->when($lock, fn ($query) => $query->sharedLock())->pluck('id');
        if ($returns->isEmpty()) {
            return [];
        }

        return InvoiceItem::query()->whereIn('invoice_id', $returns)->when($lock, fn ($query) => $query->sharedLock())->groupBy('original_item_id')
            ->selectRaw('original_item_id, SUM(quantity) quantity, SUM(discount_amount) discount_amount, SUM(line_subtotal) line_subtotal, SUM(tax_amount) tax_amount')
            ->get()->mapWithKeys(fn (InvoiceItem $sums) => [(int) $sums->original_item_id => ['quantity' => $sums->quantity,
                'discount_amount' => $sums->discount_amount, 'line_subtotal' => $sums->line_subtotal, 'tax_amount' => $sums->tax_amount]])->all();
    }
}
