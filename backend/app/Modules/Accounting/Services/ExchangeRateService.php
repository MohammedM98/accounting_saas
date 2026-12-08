<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\ExchangeRate;
use App\Modules\Core\Models\User;
use App\Support\Exceptions\ApiException;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * The exchange rates of the current company (S2-03). V-08 is checked by the Form Requests and again
 * here, where two requests can cross: the base currency under its currency row lock (SettingsService
 * locks the currencies before it moves the base, then asks assertNoneFor), one rate per currency and
 * date by the unique key. A rate is never read by a journal line, which keeps its own copy (R-06), so
 * a rate may be edited and deleted. Every write goes through the model, so it has its audit row.
 */
final class ExchangeRateService
{
    /**
     * A page of one currency's rates, newest first unless asked, with the user who entered each.
     *
     * @param  array{page?: int, per_page?: int, sort?: string, filter?: array{date_from?: string, date_to?: string}}  $query
     * @return LengthAwarePaginator<int, ExchangeRate>
     */
    public function list(int $currencyId, array $query): LengthAwarePaginator
    {
        $filter = $query['filter'] ?? [];

        return ExchangeRate::query()->with('creator:id,name')
            ->where('currency_id', $currencyId)
            ->when($filter['date_from'] ?? null, fn ($rates, string $from) => $rates->where('rate_date', '>=', $from))
            ->when($filter['date_to'] ?? null, fn ($rates, string $to) => $rates->where('rate_date', '<=', $to))
            ->orderBy('rate_date', ($query['sort'] ?? '-rate_date') === 'rate_date' ? 'asc' : 'desc')
            ->paginate(perPage: $query['per_page'] ?? 25, page: $query['page'] ?? 1);
    }

    /** @param  array<string, mixed>  $data  currency_id, rate_date, rate; $by is the signed-in user */
    public function create(array $data, User $by): ExchangeRate
    {
        return $this->write(function () use ($data, $by): ExchangeRate {
            $currency = Currency::query()->lockForUpdate()->findOrFail((int) $data['currency_id']);
            if ($currency->is_base) {
                throw new ApiException('rate_invalid', 422, ['currency_id' => [__('errors.rate_invalid', [], 'ar')]]);
            }
            $rate = new ExchangeRate(Arr::only($data, ['rate_date', 'rate']));
            $rate->currency_id = $currency->id;
            $rate->created_by = $by->id;
            $rate->save();

            return $rate;
        });
    }

    /** @param  array<string, mixed>  $data  rate_date, rate; the currency and the user who entered it are kept */
    public function update(ExchangeRate $rate, array $data): ExchangeRate
    {
        return $this->write(function () use ($rate, $data): ExchangeRate {
            $rate = ExchangeRate::query()->lockForUpdate()->findOrFail($rate->id); // two edits at once run one after the other
            $rate->update(Arr::only($data, ['rate_date', 'rate']));

            return $rate;
        });
    }

    /** The row and its audit row in one transaction, so a rate never goes without its record. */
    public function delete(ExchangeRate $rate): void
    {
        DB::transaction(fn () => ExchangeRate::query()->lockForUpdate()->findOrFail($rate->id)->delete());
    }

    /**
     * The rate of the latest rate_date on or before $date; for the base currency a rate of 1 with no
     * date, never stored; null when the currency has no rate yet.
     */
    public function latestOn(Currency $currency, string $date): ?ExchangeRate
    {
        if ($currency->is_base) {
            $base = new ExchangeRate(['rate' => Currency::BASE_RATE]);
            $base->currency_id = $currency->id;

            return $base;
        }

        return ExchangeRate::query()->where('currency_id', $currency->id)->where('rate_date', '<=', $date)
            ->orderByDesc('rate_date')->first();
    }

    /**
     * Refuses while $currency has stored rates: asked by SettingsService before it makes $currency
     * the base, under its lock of the currencies, so no rate is ever kept for the base currency
     * (V-08) and none is deleted silently. A locking read, so a rate saved just before is seen.
     */
    public function assertNoneFor(Currency $currency): void
    {
        if (ExchangeRate::query()->where('currency_id', $currency->id)->lockForUpdate()->first(['id']) !== null) {
            throw new ApiException('validation_failed', 422, ['company.base_currency_code' => [__('errors.base_currency_has_rates', [], 'ar')]]);
        }
    }

    /**
     * Runs $write in one transaction and answers the rate with the user who entered it. Two saves of
     * one currency and date at once both pass the form's check; the unique key refuses one, with the
     * form's answer (rate_date_taken).
     *
     * @param  Closure(): ExchangeRate  $write
     */
    private function write(Closure $write): ExchangeRate
    {
        try {
            $rate = DB::transaction($write);
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains($e->getMessage(), 'exchange_rates_tenant_id_currency_id_rate_date_unique')) {
                throw $e;
            }
            throw new ApiException('rate_date_taken', 422, ['rate_date' => [__('errors.rate_date_taken', [], 'ar')]]);
        }

        return $rate->load('creator:id,name');
    }
}
