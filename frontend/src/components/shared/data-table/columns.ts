import type { StatusKind } from '@/components/shared/status-badge';

// The column list a screen passes to DataTable (ui-prompts UI-4, conventions C6 "Tables"). A screen
// declares what each column holds; how it looks, aligns and sorts lives in DataTable.

export type ColumnType = 'text' | 'money' | 'date' | 'status' | 'code' | 'actions';

export type Currency = { code: string; decimal_places: number };

export type Column<Row> = {
  /** The API field, dotted for nested: 'partner.name'. Also the `sort` value. */
  key: string;
  /** Translation key of the header. */
  header: string;
  type: ColumnType;
  /** Sends sort=key, then sort=-key. */
  sortable?: boolean;
  width?: 'xs' | 'sm' | 'md' | 'lg' | 'fill';
  /** money: the base currency of /me, named in the header; or one per row, named beside each figure. */
  currency?: 'base' | ((row: Row) => Currency);
  /** status: the word set of StatusBadge. */
  status?: StatusKind;
  /** code or text: a link inside the cell. */
  href?: (row: Row) => string;
};

/** The data source: the list endpoint of C4 and the query key its pages are cached under. */
export type DataSource = {
  queryKey: readonly unknown[];
  endpoint: string;
  /** Fixed filters: { 'filter[type]': 'sales_invoice' }. */
  params?: Record<string, string>;
};

/** The list answer of C4. */
export type ListAnswer<Row> = { data: Row[]; meta: { page: number; per_page: number; total: number } };

export const WIDTH: Record<NonNullable<Column<unknown>['width']>, string> = {
  xs: 'w-16',
  sm: 'w-28',
  md: 'w-40',
  lg: 'w-64',
  fill: 'w-full',
};

/** `row['partner']['name']` for the key 'partner.name'; null when a step is missing. */
export function valueAt(row: unknown, key: string): unknown {
  let value = row;
  for (const part of key.split('.')) {
    if (value === null || typeof value !== 'object') return null;
    value = (value as Record<string, unknown>)[part];
  }
  return value ?? null;
}

/**
 * The places of the currencies every company is created with (S1-02, conventions C2). `GET /me`
 * names the base currency by its code only, so its places are read here.
 */
export const BASE_PLACES: Record<string, number> = { ILS: 2, USD: 2, JOD: 3 };

/** The request of C4, in its order: page, per_page, sort, then the source's fixed filters. */
export function listQuery(page: number, perPage: number, sort: string | null, params: Record<string, string> = {}): string {
  const query = new URLSearchParams({ page: String(page), per_page: String(perPage) });
  if (sort) query.set('sort', sort);
  for (const [name, value] of Object.entries(params)) query.set(name, value);
  return query.toString();
}
