import type { RemixiconComponentType } from '@remixicon/react';
import type { ReactNode } from 'react';
import type { StatusKind } from '@/components/shared/status-badge';
import type { Money } from '@/lib/money';

// The column list a screen passes to DataTable (ui-prompts UI-4, conventions C6 "Tables"). A screen
// declares what each column holds; how it looks, aligns and sorts lives in DataTable.

/** `moment`: a UTC moment shown `dd/mm/yyyy HH:mm` in Asia/Hebron (C1). */
export type ColumnType = 'text' | 'money' | 'date' | 'moment' | 'status' | 'code' | 'actions';

export type Currency = { code: string; decimal_places: number };

export type Column<Row> = {
  /** The API field, dotted for nested: 'partner.name'. Also the `sort` value. */
  key: string;
  /** Translation key of the header. */
  header: string;
  type: ColumnType;
  /** Sends sort=key, then sort=-key. */
  sortable?: boolean;
  /** The server's name for the sort, when it is not the key ('partner_name' for 'partner.name'). */
  sortKey?: string;
  /**
   * The least window width, in px, that shows the column: below it the column folds away, so a list with many
   * amounts keeps them in view. "الأعمدة" shows it at any width, and the user's choice then wins (decision 165).
   */
  from?: number;
  /** text: takes the room the other columns leave (128 px at least) and cuts a longer value with an ellipsis, whole in its tooltip. */
  truncate?: boolean;
  width?: 'xs' | 'sm' | 'md' | 'lg' | 'fill';
  /** money: the base currency of /me, named in the header; or one per row, named beside each figure. */
  currency?: 'base' | ((row: Row) => Currency);
  /**
   * status: the word set of StatusBadge. The value is the state, or a boolean: true is the kind's
   * first word and false its second ("نشط" / "معطَّل"), or nothing for a one-word kind.
   */
  status?: StatusKind;
  /** status: several states of the row at once, a badge each (a party both customer and supplier); the column's key is then only its name. */
  states?: (row: Row) => string[];
  /** status with `states` or `overdue`: the badges one above the other, so the column stays narrow (S3-03's two defaults). */
  stacked?: boolean;
  /** status of an invoice: the API's field that adds the badge "متأخرة" to the state (`is_overdue`). */
  overdue?: string;
  /** text: the value is a key, shown as the translation `<named>.<value>` (the Arabic name of a document type). */
  named?: string;
  /** text: shown, as a translation key, when the value is empty ("النظام" for a row with no user); none, a dash. */
  fallback?: string;
  /** text: a small badge beside the value, a translation key ("المالك" beside the owner's name); none, no badge. */
  tag?: (row: Row) => string | null;
  /** text: a code of the row shown small under the value, left to right (S3-04's ledger code, the account number); none, nothing. */
  under?: string;
  /** code: written right after the value, inside its left-to-right run (S3-03's rate: "16.0000%"). */
  suffix?: string;
  /** code, text, or status with `states`: a link inside the cell; none for this row, plain text. */
  href?: (row: Row) => string | undefined;
  /** A zero (money) or no value shows nothing, not "—": the side a line does not take (S2-09's debit and credit), a zero balance's side. */
  blankZero?: boolean;
  /**
   * The phone's card (a report's line, S2-09): 'amount' takes the card's amount place, 'beside' follows
   * it there (the balance's side), 'labelled' joins the card's second line with its header, when it has a value.
   */
  card?: 'amount' | 'beside' | 'labelled';
  /** actions: the row menu, already filtered by can() and by the row's state; none, no menu. */
  actions?: (row: Row) => RowAction<Row>[];
};

/** One entry of a row menu. */
export type RowAction<Row> = {
  key: string;
  /** Translation key. */
  label: string;
  icon?: RemixiconComponentType;
  /** The icon shows a direction (an arrow out): mirrored in the right-to-left page. */
  mirror?: boolean;
  tone?: 'neutral' | 'error';
  onSelect: (row: Row) => void;
};

/** A line of a row's view: what changed (a field), with its two values side by side; null shows a dash. */
export type RowViewLine = { key: string; label: ReactNode; values: [ReactNode, ReactNode] };
/** A fact under a row's view: a translation key and its text; `ltr` for a value read left to right. */
export type RowViewFact = { label: string; value: string | null; ltr?: boolean; href?: string };

/**
 * A row's own view (DataTable `expand`): opened under the row on a desktop, as a sheet on a phone.
 * `label` names the view, `columns` the three headings (the line's name, then the two values), `empty`
 * is said when the row has no line; all translation keys.
 */
export type RowViewSpec<Row> = {
  title: (row: Row) => string;
  label: string;
  columns: [string, string, string];
  lines: (row: Row) => RowViewLine[];
  facts: (row: Row) => RowViewFact[];
  empty: string;
};

/** The data source: the list endpoint of C4 and the query key its pages are cached under. */
export type DataSource = {
  queryKey: readonly unknown[];
  endpoint: string;
  /** Fixed filters: { 'filter[type]': 'sales_invoice' }. */
  params?: Record<string, string>;
};

/** The list answer of C4. */
export type ListAnswer<Row> = {
  data: Row[];
  /** `totals`: the sums over the whole filter, by column key, calculated by the server (C6). */
  meta: { page: number; per_page: number; total: number; totals?: Record<string, Money> };
};

/** A short list the server returns whole, with no `meta` (my sessions, at most 50): shown as one page, without the pager. */
export type WholeAnswer<Row> = Omit<ListAnswer<Row>, 'meta'> & { meta?: undefined };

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

/** The request of C4, in its order: page, per_page, sort, the page's filters (FilterBar's, from the URL), then the source's fixed ones, which win. */
export function listQuery(page: number, perPage: number, sort: string | null, params: Record<string, string> = {}, filters: [string, string][] = []): string {
  const query = new URLSearchParams({ page: String(page), per_page: String(perPage) });
  if (sort) query.set('sort', sort);
  for (const [name, value] of [...filters, ...Object.entries(params)]) query.set(name, value);
  return query.toString();
}

/** The page address's list parameters that FilterBar writes: `search` and `filter[…]`. */
export const isFilterParam = (name: string) => name === 'search' || /^filter\[[a-z_]+\]$/.test(name);
