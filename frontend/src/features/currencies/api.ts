import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api } from '@/lib/api';
import type { Money } from '@/lib/money';
import type { CurrencyNames, CurrencyValues, RateValues } from './schema';

// The calls of S2-03 part 5. Both lists are DataTable's (`GET /api/v1/currencies`, and
// `GET /api/v1/exchange-rates` for one currency, newest first). A rate is a string of eight decimals,
// never a number (conventions C2). Every write marks the currencies stale, since each carries its
// latest rate, and a rate's write marks the rates stale too.

/** A row of `GET /api/v1/currencies`; the base currency answers rate "1.00000000" with no date (decision 85). */
export type Currency = {
  id: number;
  code: string;
  name_ar: string;
  name_en: string;
  symbol: string;
  decimal_places: number;
  is_base: boolean;
  is_active: boolean;
  latest_rate: Money | null;
  latest_rate_date: string | null;
};

/** A row of `GET /api/v1/exchange-rates`. */
export type Rate = {
  id: number;
  currency_id: number;
  rate_date: string;
  rate: Money;
  created_by: { id: number; name: string | null };
  updated_at: string | null;
};

/** A currency of a select: S2-02's currency (decision 88) and S1-12's base currency (decision 75). */
export type CurrencyOption = Pick<Currency, 'id' | 'code' | 'name_ar'>;

export const currenciesQueryKey = ['currencies'] as const;
export const ratesQueryKey = ['exchange-rates'] as const;

/** The company's active currencies, a few, in one call, whole rows (places and the base flag too). */
export function useActiveCurrencies() {
  return useQuery({
    queryKey: [...currenciesQueryKey, 'active'],
    queryFn: () => api.get<{ data: Currency[] }>('/api/v1/currencies?filter[is_active]=1&per_page=100'),
    select: (answer) => answer.data,
  });
}

/** One currency of the list, for the rates pane: read from the list's own call, so the pane names what the table shows. */
export function useCurrency(id: string | undefined) {
  return useQuery({
    queryKey: [...currenciesQueryKey, 'all'],
    queryFn: () => api.get<{ data: Currency[] }>('/api/v1/currencies?per_page=100'),
    select: (answer) => answer.data.find((currency) => String(currency.id) === id),
    enabled: id !== undefined,
  });
}

/** `POST /api/v1/currencies` with the whole form, or `PUT /api/v1/currencies/{id}` with the three names. */
export function useSaveCurrency(id: number | undefined) {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (values: CurrencyValues | CurrencyNames) =>
      id === undefined ? api.post<{ data: Currency }>('/api/v1/currencies', values) : api.put<{ data: Currency }>(`/api/v1/currencies/${id}`, values),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: currenciesQueryKey }),
  });
}

/** "تعطيل" or "تفعيل"; both answer the currency. */
export function useCurrencySwitch() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ currency, on }: { currency: Currency; on: boolean }) => api.post(`/api/v1/currencies/${currency.id}/${on ? 'activate' : 'deactivate'}`),
    onSettled: () => queryClient.invalidateQueries({ queryKey: currenciesQueryKey }),
  });
}

const refresh = (queryClient: ReturnType<typeof useQueryClient>) =>
  Promise.all([queryClient.invalidateQueries({ queryKey: ratesQueryKey }), queryClient.invalidateQueries({ queryKey: currenciesQueryKey })]);

/** The latest rate of a currency on or before a date, or null: a query, for the document forms that propose it. */
export const latestRate = (currencyId: string, date: string) => ({
  queryKey: [...ratesQueryKey, 'latest', currencyId, date],
  queryFn: () => api.get<{ data: { rate: Money } | null }>(`/api/v1/exchange-rates/latest?${new URLSearchParams({ currency_id: currencyId, date }).toString()}`),
});

/** `POST /api/v1/exchange-rates` for the currency, or `PUT /api/v1/exchange-rates/{id}` with its date and rate. */
export function useSaveRate(currencyId: number, id: number | undefined) {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (values: RateValues) =>
      id === undefined ? api.post<{ data: Rate }>('/api/v1/exchange-rates', { currency_id: currencyId, ...values }) : api.put<{ data: Rate }>(`/api/v1/exchange-rates/${id}`, values),
    onSuccess: () => refresh(queryClient),
  });
}

/** `DELETE /api/v1/exchange-rates/{id}`. */
export function useDeleteRate() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (rate: Rate) => api.delete(`/api/v1/exchange-rates/${rate.id}`),
    onSettled: () => refresh(queryClient),
  });
}
