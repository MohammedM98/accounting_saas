<?php

namespace App\Modules\Trade\Http\Requests;

use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\Period;
use App\Modules\Accounting\Models\Tax;
use App\Modules\Accounting\Posting\LineRules;
use App\Modules\Trade\Enums\InvoiceType;
use App\Modules\Trade\Invoices\ItemRules;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Models\Partner;
use App\Modules\Trade\Services\ReturnLines;
use App\Support\InvalidAmount;
use App\Support\Money;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The body of S3-06 and S3-08 sent to POST /api/v1/invoices/preview while the user types. Nothing is refused
 * but the shape (items a list of at most 249): a line the server cannot read yet (not an object, a quantity
 * not above zero, a price below zero, a discount that is no amount of the currency or above the line, an
 * unknown or switched-off tax) is left out of the totals (S3-06), and so is every line while the currency is
 * no active one of the company or a foreign currency has no usable rate (V-14). A date outside every year has
 * no period; an unknown party has no due date and no credit warning. A return sends original_invoice_id and its lines
 * (S3-11): an original it cannot return leaves out every line (decision 159 (9)).
 */
final class PreviewInvoiceRequest extends FormRequest
{
    /** Before the rules, which need the company: the platform owner gets 403, not the 500 of MissingTenant. */
    public function authorize(): bool
    {
        return $this->user()?->can('create', Invoice::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'type' => ['nullable'],
            'original_invoice_id' => ['nullable'],
            'partner_id' => ['nullable'],
            'invoice_date' => ['nullable'],
            'currency_id' => ['nullable'],
            'exchange_rate' => ['nullable'],
            'prices_include_tax' => ['nullable'],
            'items' => ['present', 'array', 'list', 'max:'.ItemRules::MAX_LINES],
        ];
    }

    /** The type sent, or null when it is none. */
    public function type(): ?InvoiceType
    {
        $type = $this->validated('type');

        return InvoiceType::tryFrom(is_string($type) ? $type : '');
    }

    /** The invoice of the company the return names, when it can be returned. */
    public function original(InvoiceType $type): ?Invoice
    {
        $original = Invoice::query()->find(LineRules::id($this->validated('original_invoice_id')));

        return ReturnLines::accepts($type, $original) ? $original : null;
    }

    /**
     * The lines as sent, an empty one for what is no object.
     *
     * @return list<array<string, mixed>>
     */
    public function lines(): array
    {
        /** @var list<mixed> $sent */
        $sent = $this->validated('items');

        return array_map(fn (mixed $line) => is_array($line) ? $line : [], $sent);
    }

    /** The invoice's currency when it is an active one of the company, else null (no line is read). */
    public function currency(): ?Currency
    {
        $currency = Currency::query()->whereKey(LineRules::id($this->validated('currency_id')))->where('is_active', true)->first();
        if ($currency !== null && ! $currency->is_base && LineRules::rate($this->validated('exchange_rate')) !== null) {
            return null; // a foreign currency without a usable rate: nothing can be counted in the base currency yet
        }

        return $currency;
    }

    public function rate(): string
    {
        $rate = $this->validated('exchange_rate');

        return is_string($rate) ? $rate : Currency::BASE_RATE;
    }

    /** prices_include_tax as the save reads it; anything else is off. */
    public function pricesIncludeTax(): bool
    {
        return in_array($this->validated('prices_include_tax'), [true, 1, '1'], true);
    }

    /**
     * The lines the preview can calculate in $currency, keyed by line_no (their place in the body, from 1), each
     * with the rate of its tax (0 with none).
     *
     * @return array<int, array{quantity: string, unit_price: string, discount_amount: string|null, tax_rate: string}>
     */
    public function readableItems(?Currency $currency): array
    {
        if ($currency === null) {
            return [];
        }
        $lines = $this->lines();
        $taxIds = array_filter(array_map(fn (array $line) => LineRules::id($line['tax_id'] ?? null), $lines));
        $rates = $taxIds === [] ? collect() : Tax::query()->whereKey(array_values(array_unique($taxIds)))->where('is_active', true)->pluck('rate', 'id');

        $readable = [];
        foreach ($lines as $n => $line) {
            [$quantity, $price, $discount, $tax] = [$line['quantity'] ?? null, $line['unit_price'] ?? null, $line['discount_amount'] ?? null, $line['tax_id'] ?? null];
            if (! self::amount($quantity) || ! self::amount($price) || Money::compare($quantity, '0') <= 0 || Money::compare($price, '0') < 0
                || ($tax !== null && ! $rates->has(LineRules::id($tax)))) {
                continue;
            }
            /** @var string $quantity */
            /** @var string $price */
            if ($discount === '' || $discount === null) {
                $discount = null;
            } elseif (! self::amount($discount) || Money::compare($discount, '0') < 0
                || Money::compare(Money::round($discount, $currency->decimal_places), $discount) !== 0) {
                continue;
            }
            try {
                if ($discount !== null && Money::compare($discount, Money::mul($price, $quantity)) > 0) {
                    continue;
                }
                Money::mul($price, $quantity); // the line fits decimal(18,4)
            } catch (InvalidAmount) {
                continue;
            }
            /** @var string|null $discount */
            $readable[$n + 1] = ['quantity' => $quantity, 'unit_price' => $price, 'discount_amount' => $discount,
                'tax_rate' => $tax === null ? '0.0000' : (string) $rates->get(LineRules::id($tax))];
        }

        return $readable;
    }

    /** The party named, of the company, or null. */
    public function partner(): ?Partner
    {
        return Partner::query()->find(LineRules::id($this->validated('partner_id')));
    }

    /** invoice_date when it is a real Y-m-d date, else null. */
    public function invoiceDate(): ?string
    {
        $date = $this->validated('invoice_date');
        if (! is_string($date)) {
            return null;
        }
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        return $parsed !== false && $parsed->format('Y-m-d') === $date ? $date : null;
    }

    /** The period of any state that holds the date, null when no year of the company holds it. */
    public function period(): ?Period
    {
        $date = $this->invoiceDate();

        return $date === null ? null : Period::query()->where('start_date', '<=', $date)->where('end_date', '>=', $date)->first();
    }

    private static function amount(mixed $value): bool
    {
        return is_string($value) && preg_match(Money::AMOUNT, $value) === 1;
    }
}
