<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\ExchangeRate;
use App\Support\Exceptions\ApiException;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * The currencies of the current company (S2-03). code and decimal_places are set once, at creation,
 * and never change (screens S2, point 5); is_base follows the company's base currency through
 * SettingsService, never through here. The base currency is never switched off (V-09's part that
 * needs no entry: base_currency_locked); the row is locked first, as SettingsService locks the
 * currencies before it moves the base, so the two cannot cross. A switch to the state a currency is
 * already in writes nothing (decision 72). Every write goes through the model, so it has its audit row.
 */
final class CurrencyService
{
    /**
     * A page of the company's currencies, each with the rate of its latest stored rate_date read in
     * the page's own query, never one query per row (decision 85: the base currency answers rate 1 in
     * CurrencyResource).
     *
     * @param  array{page?: int, per_page?: int, sort?: string, filter?: array{is_active?: bool|int|string}}  $query
     * @return LengthAwarePaginator<int, Currency>
     */
    public function list(array $query): LengthAwarePaginator
    {
        $sort = $query['sort'] ?? 'code';

        return self::withLatestRate()
            ->when(isset($query['filter']['is_active']), fn ($currencies) => $currencies->where('is_active', (bool) ($query['filter']['is_active'] ?? null)))
            ->orderBy('code', str_starts_with($sort, '-') ? 'desc' : 'asc')
            ->paginate(perPage: $query['per_page'] ?? 100, page: $query['page'] ?? 1);
    }

    /** @param  array<string, mixed>  $data  code, name_ar, name_en, symbol, decimal_places */
    public function create(array $data): Currency
    {
        return $this->write(function () use ($data): Currency {
            $currency = new Currency(Arr::only($data, ['code', 'name_ar', 'name_en', 'symbol', 'decimal_places']));
            $currency->is_base = false; // the columns' defaults, set so the answer carries them
            $currency->is_active = true;
            $currency->save();

            return $currency;
        });
    }

    /** @param  array<string, mixed>  $data  name_ar, name_en, symbol; the code and the places are kept */
    public function update(Currency $currency, array $data): Currency
    {
        return $this->write(function () use ($currency, $data): Currency {
            $currency = $this->locked($currency);
            $currency->update(Arr::only($data, ['name_ar', 'name_en', 'symbol']));

            return $currency;
        });
    }

    /** Refused for the base currency (V-09, 409 base_currency_locked). */
    public function deactivate(Currency $currency): Currency
    {
        return $this->write(function () use ($currency): Currency {
            $currency = $this->locked($currency);
            if ($currency->is_base) {
                throw new ApiException('base_currency_locked', 409);
            }
            $currency->update(['is_active' => false]);

            return $currency;
        });
    }

    public function activate(Currency $currency): Currency
    {
        return $this->write(function () use ($currency): Currency {
            $currency = $this->locked($currency);
            $currency->update(['is_active' => true]);

            return $currency;
        });
    }

    /** The currency read again under a row lock, inside the transaction. */
    private function locked(Currency $currency): Currency
    {
        return Currency::query()->lockForUpdate()->findOrFail($currency->id);
    }

    /**
     * The company's currencies, each with latest_rate and latest_rate_date: two subqueries on the
     * unique key (tenant_id, currency_id, rate_date), so a page costs one query whatever its size.
     *
     * @return Builder<Currency>
     */
    private static function withLatestRate(): Builder
    {
        $latest = fn (string $column) => ExchangeRate::query()->select($column)
            ->whereColumn('exchange_rates.currency_id', 'currencies.id')->orderByDesc('rate_date')->limit(1);

        return Currency::query()->select('currencies.*')
            ->addSelect(['latest_rate' => $latest('rate'), 'latest_rate_date' => $latest('rate_date')]);
    }

    /**
     * Runs $write in one transaction and answers the currency with its latest rate, as the list does.
     * Two saves of one new code at once both pass the form's check; the unique key refuses one, with
     * the form's answer (screens S2, point 4: validation_failed).
     *
     * @param  Closure(): Currency  $write
     */
    private function write(Closure $write): Currency
    {
        try {
            $currency = DB::transaction($write);
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains($e->getMessage(), 'currencies_tenant_id_code_unique')) {
                throw $e;
            }
            throw new ApiException('validation_failed', 422, ['code' => [__('validation.unique', ['attribute' => 'code'])]]);
        }

        $answer = self::withLatestRate()->whereKey($currency->id)->sole();
        $answer->wasRecentlyCreated = $currency->wasRecentlyCreated; // a new currency answers 201

        return $answer;
    }
}
