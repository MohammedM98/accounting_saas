<?php

namespace Tests\Arch\fixtures\pure\Modules\Trade\Services;

use App\Modules\Trade\Models\Invoice;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

final class PriceCalculator
{
    public function calculate(Invoice $invoice, array $items): string
    {
        $tax = DB::table('taxes')->value('rate');
        $lines = $invoice->items;
        $places = $invoice->currency->decimal_places;
        $rate = Invoice::query()->value('exchange_rate');
        $invoice->load('items');
        $fresh = app(Invoice::class);
        $total = static::sum($items);
        $name = 'items';
        $more = [$invoice->{'items'}, $invoice->$name, data_get($invoice, 'items'), Invoice::of($invoice)];

        return Money::add($total, $invoice->total);
    }

    private static function sum(array $items): string
    {
        return Money::add('0', ...array_column($items, 'amount'));
    }
}
