import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api, ApiError } from '@/lib/api';
import { meQueryKey } from '@/lib/permissions';
import type { CompanyValues, DefaultsValues } from './schema';

// The calls of S1-12 part 5. Every write puts the server's answer in place and reads `GET /api/v1/me`
// again: the top bar's name, the print header (`company_header`) and `require_two_factor` follow.

/** `data` of `GET /api/v1/settings`. */
export type Settings = {
  company: {
    name: string;
    legal_name: string | null;
    tax_number: string | null;
    country_code: string;
    base_currency_code: string;
    timezone: string;
    locale: string;
  };
  settings: {
    company_address: string | null;
    company_phone: string | null;
    company_email: string | null;
    /** The path of `GET /api/v1/settings/logo`, empty when there is no logo. */
    logo_url: string | null;
    invoice_footer: string | null;
    default_sales_tax_id: number | null;
    default_purchase_tax_id: number | null;
    default_branch_id: number | null;
    fiscal_year_start_month: number;
    require_two_factor: boolean;
  };
  base_currency_locked: boolean;
};

export const settingsQueryKey = ['settings'] as const;

export function useSettings() {
  return useQuery({
    queryKey: settingsQueryKey,
    queryFn: () => api.get<{ data: Settings }>('/api/v1/settings'),
    select: (answer) => answer.data,
  });
}

/** A row of `GET /api/v1/document-sequences`; `example` is the server's (`SI-2026-00001`). */
export type DocumentSequence = {
  id: number;
  document_type: string;
  series: string;
  prefix: string;
  next_number: number;
  padding: number;
  example: string;
};

/** `PUT /api/v1/settings` with the fields of one tab, never another's (decision 69); the answer is as `GET`. */
export function useSaveSettings() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (body: CompanyValues | DefaultsValues) => api.put<{ data: Settings }>('/api/v1/settings', body),
    onSuccess: (answer) => {
      queryClient.setQueryData(settingsQueryKey, answer);
      void queryClient.invalidateQueries({ queryKey: meQueryKey });
    },
    // A refused base currency (`base_currency_locked`) means the lock changed since the tab opened.
    onError: () => queryClient.invalidateQueries({ queryKey: settingsQueryKey }),
  });
}

/** `POST /api/v1/settings/logo` (multipart `file`) and `DELETE /api/v1/settings/logo`. */
export function useLogo() {
  const queryClient = useQueryClient();
  const settle = () => Promise.all([queryClient.invalidateQueries({ queryKey: settingsQueryKey }), queryClient.invalidateQueries({ queryKey: meQueryKey })]);
  const upload = useMutation({
    mutationFn: (file: File) => {
      const body = new FormData();
      body.append('file', file);
      return api.post<{ data: { logo_url: string } }>('/api/v1/settings/logo', body);
    },
    onSuccess: settle,
  });
  const remove = useMutation({ mutationFn: () => api.delete('/api/v1/settings/logo'), onSuccess: settle });
  return { upload, remove };
}

/** The messages of a 422 for the given fields of a tab; none for any other refusal. */
export function fieldRefusals<Field extends string>(error: unknown, fields: readonly Field[]): Partial<Record<Field, string>> {
  if (!(error instanceof ApiError) || error.status !== 422) return {};
  return Object.fromEntries(fields.filter((name) => error.errors[name]?.[0]).map((name) => [name, error.errors[name]?.[0]])) as Partial<Record<Field, string>>;
}
