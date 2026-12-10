<?php

namespace App\Modules\Accounting\Http\Requests;

use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\Period;
use App\Modules\Accounting\Posting\LineRules;
use App\Support\Money;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The body of S2-06 sent to POST /api/v1/journal-entries/preview while the user types. Nothing is
 * refused but the shape (lines a list of at most 500) and a base amount past decimal(18,4) (PostingService):
 * a line the server cannot read yet (not an object, no currency of the company, a side that is not a non-negative amount, a foreign line without a usable rate) is left
 * out of the totals (S2-06), and a date outside every year has no period.
 */
final class PreviewJournalEntryRequest extends FormRequest
{
    /** Before the rules, which need the company: the platform owner gets 403, not the 500 of MissingTenant. */
    public function authorize(): bool
    {
        return $this->user()?->can('create', JournalEntry::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'entry_date' => ['nullable'],
            'lines' => ['present', 'array', 'list', 'max:500'],
        ];
    }

    /**
     * The lines the preview can calculate, keyed by line_no (their place in the body, from 1).
     *
     * @return array<int, array{currency_id: int, exchange_rate: string|null, debit: string|null, credit: string|null}>
     */
    public function readableLines(): array
    {
        /** @var list<mixed> $sent */
        $sent = $this->validated('lines');
        $lines = array_map(fn (mixed $line) => is_array($line) ? $line : null, $sent);
        $ids = array_filter(array_map(fn (?array $line) => self::id($line['currency_id'] ?? null), $lines));
        $currencies = $ids === [] ? collect() : Currency::query()->whereKey(array_values(array_unique($ids)))->pluck('is_base', 'id');

        $readable = [];
        foreach ($lines as $n => $line) {
            $currency = self::id($line['currency_id'] ?? null);
            $debit = $line['debit'] ?? null;
            $credit = $line['credit'] ?? null;
            $rate = $line['exchange_rate'] ?? null;
            if (! $currencies->has($currency) || ! self::side($debit) || ! self::side($credit)
                || (! $currencies->get($currency) && LineRules::rate($rate) !== null)) {
                continue;
            }
            /** @var string|null $debit */
            /** @var string|null $credit */
            $readable[$n + 1] = ['currency_id' => $currency, 'exchange_rate' => is_string($rate) ? $rate : null, 'debit' => $debit, 'credit' => $credit];
        }

        return $readable;
    }

    /** The period of any state that holds entry_date, null when no year of the company holds it or the date is not Y-m-d. */
    public function period(): ?Period
    {
        $date = $this->validated('entry_date');
        if (! is_string($date) || ! self::isDate($date)) {
            return null;
        }

        return Period::query()->where('start_date', '<=', $date)->where('end_date', '>=', $date)->first();
    }

    /** An empty side, or a non-negative amount string of at most four decimals (R-09). */
    private static function side(mixed $value): bool
    {
        return $value === null || $value === '' || (is_string($value) && preg_match(Money::AMOUNT, $value) === 1 && ! str_starts_with($value, '-'));
    }

    private static function isDate(string $date): bool
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        return $parsed !== false && $parsed->format('Y-m-d') === $date;
    }

    /** A positive integer id as sent (int or digits), else 0, which names no row. */
    private static function id(mixed $id): int
    {
        return is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : 0;
    }
}
