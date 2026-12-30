import { RiArrowDownSLine, RiArrowRightSLine, RiArrowUpSLine, RiCheckLine, RiExpandUpDownLine, RiLayoutColumnLine, RiMore2Fill } from '@remixicon/react';
import {
  rowPaginationFeature,
  rowSortingFeature,
  tableFeatures,
  useTable,
  type ColumnDef,
  type PaginationState,
  type SortingState,
} from '@tanstack/react-table';
import { keepPreviousData, useInfiniteQuery, useQuery, useQueryClient } from '@tanstack/react-query';
import { Fragment, useEffect, useMemo, useReducer, useRef, useState, useSyncExternalStore, type KeyboardEvent, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useSearchParams } from 'react-router';
import { DocText } from '@/components/shared/doc-text';
import { StateBlock } from '@/components/shared/state-block';
import { STATUS_STATES, StatusBadge } from '@/components/shared/status-badge';
import * as Badge from '@/components/ui/badge';
import * as Button from '@/components/ui/button';
import * as Checkbox from '@/components/ui/checkbox';
import * as CompactButton from '@/components/ui/compact-button';
import * as Drawer from '@/components/ui/drawer';
import * as Dropdown from '@/components/ui/dropdown';
import * as Table from '@/components/ui/table';
import { api, ApiError } from '@/lib/api';
import { formatDate, formatMoment } from '@/lib/date';
import { formatMoney, type Money } from '@/lib/money';
import { useMe } from '@/lib/permissions';
import { cn } from '@/utils/cn';
import { cellClass } from './cells';
import { BulkBar, type BulkAction, type BulkReport } from './bulk-bar';
import { BASE_PLACES, isFilterParam, listQuery, valueAt, WIDTH, type Column, type Currency, type DataSource, type ListAnswer, type RowViewSpec, type WholeAnswer } from './columns';
import { RowView } from './row-view';
import { Pager, PER_PAGE } from './pager';

// DataTable, part 1 (conventions C6 "Tables", ui-prompts UI-4): AlignUI's table.tsx driven by
// TanStack Table in manual mode. The server sorts and pages (C4: page, per_page, sort) and returns
// meta.total; the browser never sorts, pages or adds up rows. A screen passes a column list and a
// data source and styles nothing. Part 2 (PK-00-P4-16) adds the checkbox column and the bulk bar
// (only when the screen passes bulk actions), the row menu, the totals row from `meta.totals`, the
// choice of visible columns ("الأعمدة", kept in the browser per user), and the page's filters:
// FilterBar writes `search` and `filter[…]` into the address, and the table sends them and goes
// back to page 1 when they change. Tree mode (PK-04-P4-01, S2-01 and S2-08) loads one level per
// call: the top level, then a group's children when it opens, each level with its own skeleton,
// retry and "عرض المزيد"; a search turns it back into the flat paged list.

export type { BulkAction, BulkKey, BulkResult } from './bulk-bar';
export type { Column, ColumnType, DataSource, RowAction, RowViewFact, RowViewLine, RowViewSpec } from './columns';

export type DataTableProps<Row extends { id: number | string }> = {
  /** Translation key; names the table for screen readers and the phone's card list. */
  caption: string;
  columns: Column<Row>[];
  source: DataSource;
  perPage?: (typeof PER_PAGE)[number];
  /** The server's sort when the list opens: 'name', or '-invoice_date' for descending. Read once, on mount, as `perPage` is. */
  defaultSort?: string;
  /** Opens the row's document; the row is then a link (click or Enter). */
  rowHref?: (row: Row) => string;
  /** Opens the row in place instead (a dialog form, S1-11): click or Enter, the phone's card a button. */
  onRowOpen?: (row: Row) => void;
  /**
   * The row's own view, opened under it (S1-13's before and after): a click, Enter or Space opens and
   * closes it; on a phone the card opens it as a sheet titled `title`. One row open at a time.
   */
  expand?: RowViewSpec<Row>;
  /**
   * The screen shows a 422 on the page's filters beside its own fields (S1-13's date range): told the
   * errors by field, or null once the list answers. The table then asks to correct the filters instead
   * of offering a retry that would be refused again.
   */
  onFilterRefused?: (errors: Record<string, string[]> | null) => void;
  /** The safe bulk actions (print, export, delete drafts); none, no checkbox column. */
  bulkActions?: BulkAction<Row>[];
  /**
   * Sends the page address's `search` and `filter[…]` (written by the screen's FilterBar), and goes back to page 1 when they change.
   * Given names, only those: two lists on one page (S2-03) each send their own, since a list refuses another's filters.
   */
  urlFilters?: boolean | string[];
  /**
   * The row chosen in a two-pane list (S2-03), whose own list the end pane shows; null for none. Given, each row
   * says whether it is the one, and Up and Down move the choice with the focus (`onRowOpen` is told the new row).
   */
  selected?: number | string | null;
  /** Shows `meta.totals` under the ledger's double rule, as the API gives them (base-currency money columns). */
  totals?: boolean;
  /** Translation key of the text, and the next action. */
  empty: { text: string; action?: ReactNode };
  /** Tree mode; the screen's `search` turns it off, for the flat list of matches. */
  tree?: TreeSpec<Row>;
  /** A report's lines (S2-09): ids from the lines' own fields, the server's rows around them, and the answer's meta for the page. */
  report?: ReportSpec<Row>;
  /** A list's own figures (S3's statistics strip from `meta.stats`): told the answer's meta as a report's `onMeta` is. */
  onMeta?: ReportSpec<Row>['onMeta'];
};

/** The answer's meta of a report: the list's, and the report's own figures (S2-09's balances). */
export type ReportMeta = ListAnswer<unknown>['meta'] & Record<string, unknown>;

/**
 * A row the server worked out, drawn around the lines and never opened: its label ("رصيد افتتاحي"), which
 * spans the columns before its first value so no hidden column takes it, and its values by column key, as
 * the API gives them in `meta` (the balance and its side).
 */
export type EdgeRow = { label: string; values: Record<string, unknown> };

export type ReportSpec<Row> = {
  /** A report line has no id of its own: one from its fields (the entry and the line number). */
  id: (row: Omit<Row, 'id'>) => string;
  /** Above each page's lines: the opening balance on the first page, the page's opening after it. */
  before?: (meta: ReportMeta, firstPage: boolean) => EdgeRow;
  /** Under the last page's lines: the closing balance. */
  after?: (meta: ReportMeta) => EdgeRow;
  /** Told the answer's meta (the page's figure strip), or null while there is none, and whether an answer is on its way. */
  onMeta?: (meta: ReportMeta | null, loading: boolean) => void;
};

export type TreeSpec<Row> = {
  /** The filter that names a level: sent as 'null' for the top level, and a group's id for its children. */
  param: string;
  /** A row that holds others: it has the chevron. */
  isGroup: (row: Row) => boolean;
  /** Told the top level's total ("5 حسابات رئيسية"), or null while there is none to tell (loading, a search). */
  onTotal?: (total: number | null) => void;
  /** The groups open when the tree mounts, top first: the path to a row the user just saved (S2-02). */
  open?: string[];
  /** That row, marked and given the focus once it shows. */
  mark?: string;
};

/** The rows of one call of a level (the contract's 100); a longer level shows "عرض المزيد". */
const LEVEL = 100;

/** One level of a tree, page by page; the next page only when "عرض المزيد" asks for it. */
function useLevel<Row>(source: DataSource, param: string, parent: string, sort: string | null, filters: [string, string][], enabled: boolean) {
  return useInfiniteQuery({
    queryKey: [...source.queryKey, source.params ?? {}, { tree: parent, sort, filters }],
    queryFn: ({ pageParam }) => api.get<ListAnswer<Row>>(`${source.endpoint}?${listQuery(pageParam, LEVEL, sort, { ...source.params, [param]: parent }, filters)}`),
    initialPageParam: 1,
    getNextPageParam: (last) => (last.meta.page * last.meta.per_page < last.meta.total ? last.meta.page + 1 : undefined),
    // A group closed and opened again shows what it had; a write marks every level stale.
    staleTime: 60_000,
    enabled,
  });
}

type LevelQuery<Row> = ReturnType<typeof useLevel<Row>>;

/** A line of a level that is not a row (its skeleton, retry or "عرض المزيد"): across the table, or an item of the phone's list. */
function slot(place: 'table' | 'list', span: number, depth: number, key: string, node: ReactNode, test?: string) {
  const indent = { paddingInlineStart: `${depth * 1.5}rem` };
  return place === 'table' ? (
    <tr key={key} data-testid={test}>
      <td colSpan={span} className='border-b border-stroke-soft-200 px-3 py-2' style={indent}>
        {node}
      </td>
    </tr>
  ) : (
    <li key={key} style={indent}>
      {node}
    </li>
  );
}

/** "عرض المزيد" of a level; when the next page fails, the rows stay and the failure is said beside it. */
function More<Row>({ level }: { level: LevelQuery<Row> }) {
  const { t } = useTranslation();
  return (
    <div className='flex flex-wrap items-center gap-3'>
      <Button.Root variant='neutral' mode='ghost' size='xsmall' onClick={() => void level.fetchNextPage()} disabled={level.isFetchingNextPage}>
        {t('table.tree.more')}
      </Button.Root>
      {level.isFetchNextPageError && (
        <span role='alert' className='text-paragraph-sm text-error-base'>
          {t('table.tree.error')}
        </span>
      )}
    </div>
  );
}

/** A level's rows, then its "عرض المزيد"; in a table (rows) or in the phone's list (items). */
function LevelRows<Row>({ level, depth, place, span, render }: { level: LevelQuery<Row>; depth: number; place: 'table' | 'list'; span: number; render: (row: Row, depth: number) => ReactNode }) {
  const { t } = useTranslation();
  // A group being opened: a small skeleton under it.
  if (level.isPending) {
    return slot(
      place,
      span,
      depth,
      'loading',
      <div aria-busy className='flex flex-col gap-3 py-1'>
        <span className='sr-only'>{t('state.loading')}</span>
        {[0, 1].map((n) => (
          <div key={n} className='flex items-center gap-3'>
            <div className='h-3 w-12 rounded-md bg-bg-soft-200' />
            <div className='h-3 w-40 rounded-md bg-bg-soft-200' />
          </div>
        ))}
      </div>,
      place === 'table' ? 'tree-loading' : undefined,
    );
  }
  // A failed group: its own retry under it; the rest of the tree stays.
  if (level.isError && !level.isFetchNextPageError) {
    return slot(
      place,
      span,
      depth,
      'error',
      <div role='alert' className='flex flex-wrap items-center gap-3 text-paragraph-sm text-error-base'>
        {t('table.tree.error')}
        <Button.Root variant='neutral' mode='stroke' size='xsmall' onClick={() => void level.refetch()} disabled={level.isFetching}>
          {t('state.retry')}
        </Button.Root>
      </div>,
    );
  }
  return (
    <>
      {level.data!.pages.flatMap((answer) => answer.data).map((row) => render(row, depth))}
      {level.hasNextPage && slot(place, span, depth, 'more', <More level={level} />)}
    </>
  );
}

/** A group's children: asked when it opens. */
function Children<Row>({ source, tree, parent, sort, filters, ...rest }: { source: DataSource; tree: TreeSpec<Row>; parent: string; sort: string | null; filters: [string, string][]; depth: number; place: 'table' | 'list'; span: number; render: (row: Row, depth: number) => ReactNode }) {
  const level = useLevel<Row>(source, tree.param, parent, sort, filters, true);
  return <LevelRows level={level} {...rest} />;
}

const features = tableFeatures({ rowSortingFeature, rowPaginationFeature });

const toSorting = (sort: string | undefined): SortingState => (sort ? [{ id: sort.replace(/^-/, ''), desc: sort.startsWith('-') }] : []);
const toSort = (sorting: SortingState): string | null => (sorting[0] ? `${sorting[0].desc ? '-' : ''}${sorting[0].id}` : null);

/** One amount: flush right through its cell, read left to right, with tabular figures. */
function Amount({ value, currency, withCode }: { value: Money; currency: Currency; withCode: boolean }) {
  return (
    <span dir='ltr' className='num'>
      {withCode && <span className='text-text-soft-400'>{currency.code} </span>}
      {formatMoney(value, currency.decimal_places)}
    </span>
  );
}

/** A money string with no digit other than 0 ("0.0000", "-0.00"). */
const isZero = (value: unknown) => !/[1-9]/.test(String(value ?? ''));

/** `inLink`: the cell sits inside the row's own link (a phone card), so its link shows as text. */

function CellValue<Row>({ column, row, base, inLink = false }: { column: Column<Row>; row: Row; base: Currency; inLink?: boolean }) {
  const { t } = useTranslation();
  const value = valueAt(row, column.key);
  const under = column.under ? valueAt(row, column.under) : null;
  if (under !== null && under !== '') {
    return (
      <span className='flex flex-col items-start'>
        <CellValue column={{ ...column, under: undefined }} row={row} base={base} inLink={inLink} />
        <bdi dir='ltr' className='num text-paragraph-xs text-text-sub-600'>
          {String(under)}
        </bdi>
      </span>
    );
  }
  if (column.type === 'actions') return null; // The row menu: PK-00-P4-16.
  if (column.type === 'status' && column.status && column.states) {
    const badges = column.states(row).map((state) => <StatusBadge key={state} kind={column.status!} state={state as never} />);
    const to = inLink || badges.length === 0 ? undefined : column.href?.(row);
    const layout = column.stacked ? 'inline-flex flex-col items-start gap-1 whitespace-nowrap' : 'inline-flex gap-1 whitespace-nowrap';
    // A link around the badges (S3-03's defaults open S1-12), as a text cell's link.
    return to === undefined ? (
      <span className={layout}>{badges}</span>
    ) : (
      <Link to={to} onClick={(event) => event.stopPropagation()} className={cn(layout, 'rounded transition-opacity hover:opacity-75 focus-visible:focus-ring')}>
        {badges}
      </Link>
    );
  }
  // A yes/no status: the kind's first word when true; when false its second ("معطَّل"), or nothing for a one-word kind (`is_current`).
  const states: readonly string[] | null = column.type === 'status' && column.status !== undefined ? STATUS_STATES[column.status] : null;
  const yesNo = states !== null && typeof value === 'boolean';
  if (yesNo && value === false && states.length === 1) return null;
  if ((value === null || value === '') && column.blankZero) return null;
  if ((value === null || value === '') && column.fallback) return <bdi className='text-text-strong-950'>{t(column.fallback)}</bdi>;
  if (value === null || value === '') return <span className='text-text-soft-400'>—</span>;
  if (column.type === 'money' && column.blankZero && isZero(value)) return null;
  if (column.type === 'money') {
    const perRow = typeof column.currency === 'function' ? column.currency(row) : null;
    return <Amount value={value as Money} currency={perRow ?? base} withCode={perRow !== null} />;
  }
  if (column.type === 'date') return <span className='num'>{formatDate(value as string)}</span>;
  if (column.type === 'moment') return <span className='num'>{formatMoment(value as string)}</span>;
  if (column.type === 'status' && column.status) {
    // On a phone card the two badges stand side by side.
    const overdue = column.overdue ? { overdue: (valueAt(row, column.overdue) === true) as never, stacked: column.stacked && !inLink } : {};
    return <StatusBadge kind={column.status} state={(yesNo ? states[value ? 0 : 1] : value) as never} {...overdue} />;
  }
  const tag = column.tag?.(row);
  const to = inLink ? undefined : column.href?.(row);
  const words = column.named ? t(`${column.named}.${String(value)}`, { defaultValue: String(value) }) : String(value);
  const text = column.type === 'code' ? (
    <bdi dir='ltr' className='num text-text-strong-950'>
      {String(value)}
      {column.suffix}
    </bdi>
  ) : (
    // A link is left as it is: its line under the words would stop at a number's box.
    <bdi className='text-text-strong-950'>{to === undefined ? <DocText>{words}</DocText> : words}</bdi>
  );
  if (column.truncate && !inLink) {
    return (
      // The value's own box takes the ellipsis, so a Latin name loses its end, not its beginning.
      <bdi className='inline-block max-w-full truncate align-middle text-text-strong-950' title={String(value)}>
        {String(value)}
      </bdi>
    );
  }
  const shown =
    to === undefined ? (
      text
    ) : (
      <Link to={to} onClick={(event) => event.stopPropagation()} className='rounded underline-offset-4 hover:underline focus-visible:focus-ring'>
        {text}
      </Link>
    );
  if (!tag) return shown;
  // The value gives way on a narrow card, never the badge.
  return (
    <span className='flex min-w-0 items-center gap-2'>
      <span className='min-w-0 truncate'>{shown}</span>
      <Badge.Root variant='lighter' color='blue' size='small' className='shrink-0'>
        {t(tag)}
      </Badge.Root>
    </span>
  );
}


// The ticked row's tint and the thin accent bar on its leading edge (R1 region 4).
const tickedCell = 'bg-primary-alpha-10';
const tickedBar = 'relative before:absolute before:inset-y-1 before:start-0 before:w-0.5 before:rounded-full before:bg-primary-base';

const onResize = (tell: () => void) => {
  window.addEventListener('resize', tell);
  return () => window.removeEventListener('resize', tell);
};

/** The columns the window is too narrow for (`from`), the sorted one kept so its order can be seen and changed, as one string so an unchanged answer draws nothing again. No media queries: a wide screen. */
function useFolded<Row>(columns: Column<Row>[], sorted: string | undefined): string {
  return useSyncExternalStore(onResize, () =>
    typeof window.matchMedia !== 'function' ? '' : columns.filter((c) => c.from !== undefined && c.key !== sorted && !window.matchMedia(`(min-width: ${c.from}px)`).matches).map((c) => c.key).join(' '),
  );
}

/** The visible-columns choice, per user and table, in this browser; storage may be refused. Until the user chooses, the folded columns hide. */
function useHiddenColumns(userId: number | undefined, table: string, folded: string) {
  const key = userId === undefined ? null : `table-columns:${userId}:${table}`;
  const [version, bump] = useReducer((n: number) => n + 1, 0);
  const hidden = useMemo<string[]>(() => {
    void version;
    const untouched = folded === '' ? [] : folded.split(' ');
    // Until /me answers, there is no choice to read; the user's then applies once.
    if (!key) return untouched;
    try {
      const stored: unknown = JSON.parse(localStorage.getItem(key) ?? 'null');
      return Array.isArray(stored) ? stored.filter((k): k is string => typeof k === 'string') : untouched;
    } catch {
      return untouched;
    }
  }, [key, version, folded]);
  const toggle = (column: string) => {
    if (!key) return;
    try {
      localStorage.setItem(key, JSON.stringify(hidden.includes(column) ? hidden.filter((k) => k !== column) : [...hidden, column]));
    } catch {
      // Storage refused (a private window): the choice holds for nothing, and the table shows every column.
    }
    bump();
  };
  return [hidden, toggle] as const;
}

/** "الأعمدة": tick the columns to show. The first names the row and stays; the row menu is not a column to choose. */
function ColumnsMenu<Row>({ columns, hidden, onToggle }: { columns: Column<Row>[]; hidden: string[]; onToggle: (key: string) => void }) {
  const { t } = useTranslation();
  return (
    <Dropdown.Root>
      <Dropdown.Trigger asChild>
        <Button.Root variant='neutral' mode='stroke' size='xsmall'>
          <Button.Icon as={RiLayoutColumnLine} />
          {t('table.columns')}
        </Button.Root>
      </Dropdown.Trigger>
      <Dropdown.Content align='end' className='w-64'>
        {columns
          .filter((c) => c.type !== 'actions')
          .map((column, index) => {
            const shown = index === 0 || !hidden.includes(column.key);
            return (
              <Dropdown.Item
                key={column.key}
                role='menuitemcheckbox'
                aria-checked={shown}
                disabled={index === 0}
                onSelect={(event) => {
                  event.preventDefault();
                  onToggle(column.key);
                }}
              >
                <Dropdown.ItemIcon as={RiCheckLine} className={cn(!shown && 'invisible')} aria-hidden />
                {t(column.header)}
              </Dropdown.Item>
            );
          })}
      </Dropdown.Content>
    </Dropdown.Root>
  );
}

/** The row menu: the actions the screen gives for this row; none, no button. `open` and `onOpenChange`: Shift+F10 on the row. */
function RowMenu<Row>({
  column,
  row,
  label,
  open,
  onOpenChange,
  onCloseAutoFocus,
}: {
  column: Column<Row>;
  row: Row;
  label: string;
  open?: boolean;
  onOpenChange?: (open: boolean) => void;
  onCloseAutoFocus?: (event: Event) => void;
}) {
  const { t } = useTranslation();
  const actions = column.actions?.(row) ?? [];
  if (actions.length === 0) return null;
  return (
    <Dropdown.Root open={open} onOpenChange={onOpenChange}>
      <Dropdown.Trigger asChild>
        <CompactButton.Root variant='ghost' size='large' aria-label={t('table.rowMenu', { label })} onClick={(event) => event.stopPropagation()}>
          <CompactButton.Icon as={RiMore2Fill} />
        </CompactButton.Root>
      </Dropdown.Trigger>
      {/* The menu renders in a portal, but React events still bubble to the row: they stop here. */}
      <Dropdown.Content align='end' className='w-56' onCloseAutoFocus={onCloseAutoFocus} onClick={(event) => event.stopPropagation()} onKeyDown={(event) => event.stopPropagation()}>
        {actions.map((action) => (
          <Dropdown.Item key={action.key} onSelect={() => action.onSelect(row)} className={cn(action.tone === 'error' && 'text-error-base')}>
            {action.icon && <Dropdown.ItemIcon as={action.icon} aria-hidden className={cn(action.tone === 'error' && 'text-error-base', action.mirror && 'mirror-rtl')} />}
            {t(action.label)}
          </Dropdown.Item>
        ))}
      </Dropdown.Content>
    </Dropdown.Root>
  );
}

export function DataTable<Row extends { id: number | string }>({
  caption,
  columns,
  source,
  perPage = 25,
  defaultSort,
  rowHref,
  onRowOpen,
  expand,
  onFilterRefused,
  bulkActions,
  urlFilters,
  selected,
  totals,
  empty,
  tree,
  report,
  onMeta,
}: DataTableProps<Row>) {
  const { t } = useTranslation();
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const [sorting, setSorting] = useState<SortingState>(() => toSorting(defaultSort));
  const [pagination, setPagination] = useState<PaginationState>({ pageIndex: 0, pageSize: perPage });
  // The screen names the sorted column by its key; the server may know it by another name.
  const sortKey = columns.find((c) => c.key === sorting[0]?.id)?.sortKey;
  const sort = toSort(sortKey ? [{ ...sorting[0]!, id: sortKey }] : sorting);

  // The page's filters, as FilterBar wrote them into the address; a change goes back to page 1.
  const [address] = useSearchParams();
  // A filter with no value filters nothing ("الكل" kept in the address).
  const filterNames = Array.isArray(urlFilters) ? urlFilters.join(' ') : null;
  const filters = useMemo(
    () => (urlFilters ? [...address].filter(([name, value]) => isFilterParam(name) && value !== '' && (filterNames === null || filterNames.split(' ').includes(name))) : []),
    [address, urlFilters, filterNames],
  );
  // The screen's own params (a record's filter) count as filters too.
  const filterKey = JSON.stringify([filters, source.params ?? null]);
  const [seenFilters, setSeenFilters] = useState(filterKey);
  if (seenFilters !== filterKey) {
    setSeenFilters(filterKey);
    setPagination((p) => ({ ...p, pageIndex: 0 }));
  }

  // A money column with no currency is in the base currency.
  const needsBase = columns.some((c) => c.type === 'money' && typeof c.currency !== 'function');
  const me = useMe();
  const code = me.data?.company?.base_currency_code;
  // Every company's base currency is one of the three it is created with; an unknown one shows the API's four places.
  const base: Currency = { code: code ?? '', decimal_places: (code ? BASE_PLACES[code] : undefined) ?? 4 };

  // The row whose menu is open: by a click on its button, or by Shift+F10 on the row.
  const [menuFor, setMenuFor] = useState<string | null>(null);
  const byKeyboard = useRef(false);
  const [hidden, toggleHidden] = useHiddenColumns(me.data?.user.id, `${source.endpoint}:${caption}`, useFolded(columns, sorting[0]?.id));
  // Hiding the sorted column leaves no header to show or change the order: back to the list's own.
  const toggleColumn = (key: string) => {
    if (sorting[0]?.id === key && !hidden.includes(key)) {
      setSorting(toSorting(defaultSort === key || defaultSort === `-${key}` ? undefined : defaultSort));
      setPagination((p) => ({ ...p, pageIndex: 0 }));
    }
    toggleHidden(key);
  };
  const region = useRef<HTMLDivElement>(null);
  const visible = useMemo(() => columns.filter((c, index) => index === 0 || c.type === 'actions' || !hidden.includes(c.key)), [columns, hidden]);

  const page = pagination.pageIndex + 1;
  // Tree mode, unless a search asks for the flat list of matches at every level.
  const treeOn = tree !== undefined && !filters.some(([name]) => name === 'search');
  const list = useQuery({
    queryKey: [...source.queryKey, source.params ?? {}, { page, perPage: pagination.pageSize, sort, filters }],
    queryFn: async () => {
      const answer = await api.get<ListAnswer<Row> | WholeAnswer<Row>>(`${source.endpoint}?${listQuery(page, pagination.pageSize, sort, source.params, filters)}`);
      return report ? { ...answer, data: answer.data.map((row) => ({ ...row, id: report.id(row) })) } : answer;
    },
    placeholderData: keepPreviousData,
    enabled: !treeOn,
  });
  const top = useLevel<Row>(source, tree?.param ?? '', 'null', sort, filters, treeOn);
  // The groups open, at first the ones the screen names; a new sort or filter starts with every group closed.
  // The screen's own params (S2-01's balances date) change the numbers, not the rows: the groups stay open.
  const treeKey = JSON.stringify([sort, filters]);
  const [openGroups, setOpenGroups] = useState<{ key: string; ids: Set<string> }>(() => ({ key: treeKey, ids: new Set(tree?.open) }));
  // The marked row takes the focus once, in the table or the phone's list, whichever shows.
  const marked = useRef(false);
  const takeMark = (element: HTMLElement | null) => {
    if (!element || marked.current || !(element.checkVisibility?.() ?? true)) return;
    marked.current = true;
    element.scrollIntoView({ block: 'center' });
    element.focus({ preventScroll: true });
  };
  const opened = openGroups.key === treeKey ? openGroups.ids : new Set<string>();
  const toggleGroup = (id: string, on: boolean) => {
    const ids = new Set(opened);
    if (on) ids.add(id);
    else ids.delete(id);
    setOpenGroups({ key: treeKey, ids });
  };
  const topTotal = treeOn && top.data ? top.data.pages[0]!.meta.total : null;
  const tellTotal = useRef(tree?.onTotal);
  useEffect(() => {
    tellTotal.current = tree?.onTotal;
  });
  useEffect(() => {
    tellTotal.current?.(topTotal);
  }, [topTotal]);
  // A 422 on the filters goes to the screen, which shows it beside its field.
  const current = treeOn ? top : list;
  const refused = onFilterRefused && current.error instanceof ApiError && current.error.status === 422 ? current.error : null;
  const tellRefused = useRef(onFilterRefused);
  useEffect(() => {
    tellRefused.current = onFilterRefused;
  });
  useEffect(() => {
    tellRefused.current?.(refused ? refused.errors : null);
  }, [refused]);
  // A report's meta goes to its page (the figure strip), and none while the report has no answer to show.
  // Another page keeps the strip; other filters clear it until their answer comes.
  const [answeredFilters, setAnsweredFilters] = useState(filterKey);
  if (list.data && !list.isPlaceholderData && answeredFilters !== filterKey) setAnsweredFilters(filterKey);
  const metaWanted = report?.onMeta ?? onMeta;
  const reportMeta =
    metaWanted && !list.isError && list.data?.meta && (!list.isPlaceholderData || answeredFilters === filterKey) ? (list.data.meta as ReportMeta) : null;
  const reportLoading = Boolean(metaWanted) && list.isFetching;
  const tellMeta = useRef(metaWanted);
  useEffect(() => {
    tellMeta.current = metaWanted;
  });
  useEffect(() => {
    tellMeta.current?.(reportMeta, reportLoading);
  }, [reportMeta, reportLoading]);
  // The row whose view is open under it, and the row whose sheet is open on a phone.
  const [expanded, setExpanded] = useState<string | null>(null);
  const [sheet, setSheet] = useState<Row | null>(null);

  // A whole list (no `meta`) is one page of all its rows, with no pager; a tree shows "عرض المزيد" instead.
  const paged = !treeOn && list.data?.meta !== undefined;
  const topRows = top.data?.pages.flatMap((answer) => answer.data);
  const meta: ListAnswer<Row>['meta'] | undefined = treeOn
    ? top.data?.pages[0]!.meta
    : list.data && (list.data.meta ?? { page: 1, per_page: Math.max(1, list.data.data.length), total: list.data.data.length });

  // Ticking is kept for the current page only: a new page, size, sort or filter starts with none.
  const pageKey = JSON.stringify([page, pagination.pageSize, sort, filterKey]);
  const [ticked, setTicked] = useState<{ page: string; ids: Set<string> }>({ page: '', ids: new Set() });
  const tickedIds = ticked.page === pageKey ? ticked.ids : new Set<string>();
  const setTicks = (ids: Iterable<string>) => setTicked({ page: pageKey, ids: new Set(ids) });
  // What the last bulk action could not do, on any page of this list (its rows may have been the last page's); other ticks replace it.
  const listKey = JSON.stringify([pagination.pageSize, sort, filterKey]);
  const [bulkReport, setBulkReport] = useState<{ list: string; report: BulkReport | null }>({ list: '', report: null });
  const tick = (ids: Iterable<string>) => {
    setBulkReport({ list: '', report: null });
    setTicks(ids);
  };
  // An open view or sheet belongs to the page it was opened on.
  const [viewPage, setViewPage] = useState(pageKey);
  if (viewPage !== pageKey) {
    setViewPage(pageKey);
    setExpanded(null);
    setSheet(null);
  }

  const byKey = useMemo(() => new Map(columns.map((c) => [c.key, c])), [columns]);
  const columnDefs = useMemo<ColumnDef<typeof features, Row>[]>(
    () =>
      visible.map((column) => ({
        id: column.key,
        accessorFn: (row: Row) => valueAt(row, column.key),
        header: column.header,
        enableSorting: Boolean(column.sortable),
        sortDescFirst: false,
      })),
    [visible],
  );

  const table = useTable({
    features,
    columns: columnDefs,
    data: (treeOn ? topRows : list.data?.data) ?? [],
    getRowId: (row) => String(row.id),
    manualSorting: true,
    manualPagination: true,
    enableMultiSort: false,
    enableSortingRemoval: false,
    rowCount: meta?.total ?? 0,
    state: { sorting, pagination },
    // A new sort starts again from the first page.
    onSortingChange: (updater) => {
      setSorting(updater);
      setPagination((p) => ({ ...p, pageIndex: 0 }));
    },
    onPaginationChange: setPagination,
  });

  // A page past the end (rows were removed meanwhile): back to the last page there is.
  const answered = meta;
  const last = answered ? Math.max(1, Math.ceil(answered.total / answered.per_page)) : 1;
  if (answered && answered.page > last && pagination.pageIndex === answered.page - 1) setPagination({ ...pagination, pageIndex: last - 1 });

  if (current.isPending || (needsBase && me.isPending)) return <StateBlock state='loading' shape={treeOn ? 'tree' : 'list'} />;
  if (refused) return <StateBlock state='empty' text={t('table.refused')} />;
  // Also when a later page, sort or size fails: the old rows would otherwise stay as if nothing happened.
  // In a tree, a failed "عرض المزيد" keeps the rows (More says it).
  const failed = current.isError && !(treeOn && top.isFetchNextPageError) ? current : needsBase && me.isError ? me : null;
  if (failed) {
    return (
      <StateBlock
        state='error'
        message={(failed.error as { message?: string }).message || t('table.error')}
        onRetry={() => void failed.refetch()}
        retrying={failed.isFetching}
      />
    );
  }
  const rows = table.getRowModel().rows;
  // A report's rows around the lines: above every page's, and under the last page's, by the page of the
  // answer shown (the one before while the next loads).
  const reportAnswer = report ? (meta as ReportMeta) : null;
  const edges = {
    before: reportAnswer && report!.before?.(reportAnswer, reportAnswer.page === 1),
    after: reportAnswer && reportAnswer.page >= last ? report!.after?.(reportAnswer) : undefined,
  };
  const header = (column: Column<Row>) => (
    <>
      {t(column.header)}
      {column.type === 'money' && typeof column.currency !== 'function' && (
        <>
          {' '}
          <bdi dir='ltr'>({base.code})</bdi>
        </>
      )}
    </>
  );
  // The row's name, for its checkbox, its menu and the bulk report: its first column, or its first
  // text when that is empty (a draft has no number yet), else its id.
  const nameColumns = [columns[0]!, ...columns.filter((c) => c.type === 'text')];
  const nameOf = (row: Row) => {
    const column = nameColumns.find((c) => valueAt(row, c.key) !== null && valueAt(row, c.key) !== '');
    if (!column) return String(row.id);
    const value = String(valueAt(row, column.key));
    return column.named ? t(`${column.named}.${value}`, { defaultValue: value }) : value;
  };
  const selectable = Boolean(bulkActions?.length);
  const tickedRows = rows.filter((row) => tickedIds.has(row.id)).map((row) => row.original);
  const allTicked = rows.length > 0 && tickedRows.length === rows.length;
  const toggleRow = (id: string) => tick(tickedIds.has(id) ? [...tickedIds].filter((k) => k !== id) : [...tickedIds, id]);
  const menuColumn = visible.find((c) => c.type === 'actions');

  const reported = bulkReport.list === listKey ? bulkReport.report : null;
  const bulkBar = selectable && (tickedRows.length > 0 || reported) && (
    <BulkBar
      key={listKey}
      rows={tickedRows}
      resting={rows.length === 0}
      actions={bulkActions!}
      label={nameOf}
      report={reported}
      onReport={(next) => setBulkReport({ list: listKey, report: next })}
      onClear={() => {
        tick([]);
        // The button leaves with the bar.
        setTimeout(() => region.current?.focus());
      }}
      onSettled={(failedIds, reload) => {
        setTicks(failedIds.map(String));
        // With nothing left ticked the bar and its buttons leave: the focus goes to the table, not the page's top.
        if (failedIds.length === 0) setTimeout(() => region.current?.focus());
        if (reload) void queryClient.invalidateQueries({ queryKey: source.queryKey });
      }}
    />
  );
  // The same region as the table's, so the focus a bulk delete left on it stays when the last row went.
  if (meta!.total === 0) {
    return (
      <div ref={region} tabIndex={-1} className='flex flex-col gap-3 outline-none'>
        <StateBlock state='empty' text={t(empty.text)} action={empty.action} />
        {bulkBar}
      </div>
    );
  }

  // The phone's card: the first three columns, and beside the first the first later amount, else the first later status.
  const shown = visible.filter((c) => c.type !== 'actions');
  // A tree card keeps its line for the name: only a money column takes the amount's place there.
  const amount = shown.find((c) => c.card === 'amount') ?? shown.slice(3).find((c) => c.type === 'money') ?? (tree ? undefined : shown.slice(3).find((c) => c.type === 'status'));
  const beside = shown.filter((c) => c.card === 'beside');
  // Shown with their header, only when they have a value (a line's debit or its credit).
  const labelled = shown.filter((c) => c.card === 'labelled');
  // A document's card keeps its status badge beside the amount (S2-05, S3's lists): under it, after the first three.
  const badge = !tree && amount?.type === 'money' ? shown.slice(3).find((c) => c.type === 'status') : undefined;
  const opens = Boolean(rowHref ?? onRowOpen ?? expand);
  const view = (row: Row) => expand && <RowView label={expand.label} columns={expand.columns} lines={expand.lines(row)} facts={expand.facts(row)} empty={expand.empty} />;
  const open = (row: Row) => {
    if (onRowOpen) onRowOpen(row);
    else if (rowHref) void navigate(rowHref(row));
    else if (expand) setExpanded((id) => (id === String(row.id) ? null : String(row.id)));
  };
  // The row's keys (S1-08 part 7, every list): Up and Down move between rows, Enter opens the row,
  // Shift+F10 or the menu key opens its row menu. Only on the row itself, not on a control inside it.
  const rowKey = (event: KeyboardEvent<HTMLTableRowElement>, row: Row) => {
    if (event.target !== event.currentTarget) return;
    const down = event.key === 'ArrowDown';
    // In a tree, Left opens a group and Right closes it: the arrow keys of a tree, mirrored for the right-to-left page (S2-01 part 7).
    if (treeOn && tree.isGroup(row) && (event.key === 'ArrowLeft' || event.key === 'ArrowRight')) {
      event.preventDefault();
      toggleGroup(String(row.id), event.key === 'ArrowLeft');
      return;
    }
    if (down || event.key === 'ArrowUp') {
      event.preventDefault();
      // The next row, past an open row's view.
      let step = down ? event.currentTarget.nextElementSibling : event.currentTarget.previousElementSibling;
      while (step && !step.hasAttribute('data-row-id')) step = down ? step.nextElementSibling : step.previousElementSibling;
      if (step instanceof HTMLElement) {
        step.focus();
        // In a two-pane list the choice follows: the end pane shows the new row's list.
        const next = selected !== undefined && onRowOpen ? rows.find((r) => r.id === step.getAttribute('data-row-id')) : undefined;
        if (next) onRowOpen!(next.original);
      }
    } else if (event.key === 'Enter' || (event.key === ' ' && expand && !onRowOpen && !rowHref)) {
      event.preventDefault();
      open(row);
    } else if (event.key === ' ' && selectable) {
      // Space ticks the row for the bulk bar (S3-01 part 7).
      event.preventDefault();
      toggleRow(String(row.id));
    } else if ((event.key === 'F10' && event.shiftKey) || event.key === 'ContextMenu') {
      if (!menuColumn?.actions?.(row).length) return;
      event.preventDefault();
      byKeyboard.current = true;
      setMenuFor(String(row.id));
    }
  };
  // A menu the keyboard opened gives the focus back to its row, so Up and Down go on working.
  const backToRow = (id: string) => (event: Event) => {
    if (!byKeyboard.current) return;
    byKeyboard.current = false;
    event.preventDefault();
    region.current?.querySelector<HTMLElement>(`tr[data-row-id="${CSS.escape(id)}"]`)?.focus();
  };
  const sums = totals ? meta!.totals : undefined;
  // A sum is shown for a money column in the base currency only: a column of mixed currencies has none.
  const summed = (column: Column<Row>) => column.type === 'money' && typeof column.currency !== 'function' && sums?.[column.key] !== undefined;
  const labelAt = visible.findIndex((column) => !summed(column));
  const stop = { onClick: (event: { stopPropagation: () => void }) => event.stopPropagation() };
  const span = visible.length + (selectable ? 1 : 0);
  // A row's name for its chevron: its first text column ("فتح الأصول"), else the row's name.
  const titleColumn = columns.find((c) => c.type === 'text');
  const titleOf = (row: Row) => (titleColumn && valueAt(row, titleColumn.key) !== null ? String(valueAt(row, titleColumn.key)) : nameOf(row));
  // The top level past its first 100.
  const topMore = (place: 'table' | 'list') => treeOn && top.hasNextPage && slot(place, span, 0, 'more', <More level={top} />);

  // A group's chevron: it points to the start when closed and down when open (the icon mirrored for the right-to-left page).
  const chevron = (row: Row) => {
    const id = String(row.id);
    const isOpen = opened.has(id);
    return (
      <CompactButton.Root
        variant='ghost'
        size='large'
        aria-expanded={isOpen}
        aria-label={t(isOpen ? 'table.tree.close' : 'table.tree.open', { label: titleOf(row) })}
        onClick={(event) => {
          event.stopPropagation();
          toggleGroup(id, !isOpen);
        }}
        className='focus-visible:focus-ring'
      >
        <CompactButton.Icon as={isOpen ? RiArrowDownSLine : RiArrowRightSLine} className={cn(!isOpen && 'mirror-rtl')} />
      </CompactButton.Root>
    );
  };
  // The first cell of a tree row: set in by its depth, then the chevron of a group or the room of one.
  const treeLead = (row: Row, depth: number, node: ReactNode) => (
    <span className='flex items-center gap-1.5' style={{ paddingInlineStart: `${depth * 1.5}rem` }}>
      {tree!.isGroup(row) ? chevron(row) : <span aria-hidden className='size-6 shrink-0' />}
      {node}
    </span>
  );
  // An open group's children, under it, in the table or the phone's list.
  const children = (row: Row, depth: number, place: 'table' | 'list') =>
    opened.has(String(row.id)) && (
      <Children<Row>
        source={source}
        tree={tree!}
        parent={String(row.id)}
        sort={sort}
        filters={filters}
        depth={depth + 1}
        place={place}
        span={span}
        render={place === 'table' ? tableRow : phoneItem}
      />
    );

  /** A row of the table; `depth` is its level in a tree, null outside one. */
  function tableRow(original: Row, depth: number | null): ReactNode {
    const id = String(original.id);
    const isTicked = tickedIds.has(id);
    const isOpen = Boolean(expand) && expanded === id;
    const focusable = opens || depth !== null;
    const isMarked = depth !== null && tree!.mark === id;
    const isChosen = selected !== undefined && selected !== null && String(selected) === id;
    return (
      <Fragment key={id}>
        <Table.Row
          ref={isMarked ? takeMark : undefined}
          data-marked={isMarked || undefined}
          data-selected={isTicked || undefined}
          aria-selected={selected === undefined ? undefined : isChosen}
          aria-expanded={expand && !onRowOpen && !rowHref ? isOpen : undefined}
          aria-controls={isOpen ? `view-${id}` : undefined}
          data-open={isOpen || undefined}
          data-depth={depth ?? undefined}
          tabIndex={focusable ? 0 : undefined}
          onClick={opens ? () => open(original) : undefined}
          data-row-id={id}
          onKeyDown={focusable ? (event) => rowKey(event, original) : undefined}
          // The menu key also sends the browser's own context menu: not over the row menu.
          onContextMenu={focusable ? (event) => event.target === event.currentTarget && event.preventDefault() : undefined}
          className={cn(opens && 'cursor-pointer', focusable && 'focus-visible:focus-ring')}
        >
          {selectable && (
            // A click on the box ticks the row and does not open it.
            <Table.Cell className={cn(cellClass, isTicked && cn(tickedCell, tickedBar))} {...stop}>
              <Checkbox.Root aria-label={t('table.selectRow', { label: nameOf(original) })} checked={isTicked} onCheckedChange={() => toggleRow(id)} />
            </Table.Cell>
          )}
          {visible.map((column, index) => (
            <Table.Cell
              key={column.key}
              data-type={column.type}
              className={cn(cellClass, column.truncate && 'w-full max-w-0', (isTicked || isMarked || isChosen) && tickedCell, (isMarked || isChosen) && index === 0 && tickedBar, isOpen && 'bg-bg-weak-50')}
            >
              {column.type === 'actions' ? (
                <RowMenu
                  column={column}
                  row={original}
                  label={nameOf(original)}
                  open={menuFor === id}
                  onOpenChange={(on) => setMenuFor(on ? id : null)}
                  onCloseAutoFocus={backToRow(id)}
                />
              ) : index === 0 && depth !== null ? (
                treeLead(original, depth, <CellValue column={column} row={original} base={base} />)
              ) : (
                <CellValue column={column} row={original} base={base} />
              )}
            </Table.Cell>
          ))}
        </Table.Row>
        {isOpen && (
          <tr data-view-of={id} id={`view-${id}`}>
            <td colSpan={span} className='border-b border-stroke-soft-200 bg-bg-weak-50 px-3 py-4'>
              {view(original)}
            </td>
          </tr>
        )}
        {depth !== null && children(original, depth, 'table')}
      </Fragment>
    );
  }

  /** A report's row of the server's figures: shaded, never opened, a cell only where it has a value. */
  function edgeRow({ label, values }: EdgeRow, key: string): ReactNode {
    const first = visible.findIndex((column) => column.key in values);
    const span = first < 1 ? (first === -1 ? visible.length : 1) : first;
    return (
      <Table.Row key={key} data-edge={key}>
        {selectable && <Table.Cell className={cn(cellClass, 'bg-bg-weak-50')} />}
        <Table.Cell colSpan={span} className={cn(cellClass, 'bg-bg-weak-50 text-label-sm')}>
          {label}
        </Table.Cell>
        {visible.slice(span).map((column) => (
          <Table.Cell key={column.key} data-type={column.type} className={cn(cellClass, 'bg-bg-weak-50 text-label-sm')}>
            {column.key in values && <CellValue column={column} row={values as Row} base={base} />}
          </Table.Cell>
        ))}
      </Table.Row>
    );
  }

  /** The same row as a phone card: its text first, its figures after it. */
  function edgeItem({ label, values }: EdgeRow, key: string): ReactNode {
    return (
      <li key={key} data-edge={key} className='flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1 rounded-xl bg-bg-weak-50 p-3 text-label-sm ring-1 ring-stroke-soft-200 ring-inset'>
        <span>{label}</span>
        <span className='flex items-baseline gap-1.5'>
          {shown.filter((column) => column.key in values).map((column) => (
            <CellValue key={column.key} column={column} row={values as Row} base={base} />
          ))}
        </span>
      </li>
    );
  }

  /**
   * A card of the phone's list; in a tree, the code and name on one line set in by depth, the rest in the
   * row's own screen (S2-01 part 1). A search of a tree keeps that line and puts the third column under it
   * (the path), so a card looks the same in both.
   */
  function phoneItem(original: Row, depth: number | null): ReactNode {
    const id = String(original.id);
    const [lead, ...rest] = tree ? shown.slice(0, 2) : shown.slice(0, 3);
    const under = tree && depth === null ? shown.slice(2, 3) : [];
    const isTicked = tickedIds.has(id);
    const leadValue = lead && <CellValue column={lead} row={original} base={base} inLink={opens} />;
    const body =
      !tree ? (
        <>
          {/* Spans, not divs: the card may be a button, which holds inline content only. */}
          <span className='flex items-baseline justify-between gap-3'>
            {lead && <span className='min-w-0 truncate text-label-sm'>{leadValue}</span>}
            {amount && (
              <span className='flex shrink-0 items-baseline gap-1.5 text-label-sm text-text-strong-950'>
                <CellValue column={amount} row={original} base={base} inLink={opens} />
                {beside.map((column) => (
                  <CellValue key={column.key} column={column} row={original} base={base} inLink={opens} />
                ))}
              </span>
            )}
          </span>
          <span className='flex flex-wrap items-center gap-x-3 gap-y-1 text-paragraph-sm text-text-sub-600'>
            {[...rest, ...(badge ? [badge] : [])].map((column) => (
              <span key={column.key}>
                <CellValue column={column} row={original} base={base} inLink={opens} />
              </span>
            ))}
            {labelled
              .filter((column) => !(column.type === 'money' && column.blankZero && isZero(valueAt(original, column.key))))
              .map((column) => (
                <span key={column.key} className='flex items-baseline gap-1'>
                  {header(column)}
                  <CellValue column={column} row={original} base={base} inLink={opens} />
                </span>
              ))}
          </span>
        </>
      ) : (
        <>
          <span className='flex min-w-0 items-baseline gap-2 text-label-sm'>
            {lead && <span className='shrink-0'>{leadValue}</span>}
            {rest.map((column) => (
              <span key={column.key} className='min-w-0 truncate'>
                <CellValue column={column} row={original} base={base} inLink={opens} />
              </span>
            ))}
            {amount && (
              <span className='ms-auto flex shrink-0 items-baseline gap-1.5 text-text-strong-950'>
                <CellValue column={amount} row={original} base={base} inLink={opens} />
                {beside.map((column) => (
                  <CellValue key={column.key} column={column} row={original} base={base} inLink={opens} />
                ))}
              </span>
            )}
          </span>
          {under.map((column) => (
            <span key={column.key} className='text-paragraph-sm text-text-sub-600'>
              <CellValue column={column} row={original} base={base} inLink={opens} />
            </span>
          ))}
        </>
      );
    const isMarked = depth !== null && tree!.mark === id;
    const mark = isMarked ? { ref: takeMark, 'data-marked': true } : {};
    const card = cn('flex min-w-0 flex-1 flex-col gap-1.5 rounded-xl p-3 ring-1 ring-stroke-soft-200 ring-inset', (isTicked || isMarked) && tickedCell, isMarked && 'ring-primary-base');
    return (
      <Fragment key={id}>
        <li className='flex items-center gap-1' style={depth ? { paddingInlineStart: `${depth * 1.5}rem` } : undefined}>
          {selectable && <Checkbox.Root aria-label={t('table.selectRow', { label: nameOf(original) })} checked={isTicked} onCheckedChange={() => toggleRow(id)} />}
          {depth !== null && (tree!.isGroup(original) ? chevron(original) : <span aria-hidden className='size-6 shrink-0' />)}
          {/* onRowOpen before rowHref, as open() does for the desktop row; a row's own view opens as a sheet. */}
          {onRowOpen || (expand && !rowHref) ? (
            <button {...mark} type='button' onClick={() => (onRowOpen ? onRowOpen(original) : setSheet(original))} className={cn(card, 'text-start hover:bg-bg-weak-50 active:bg-bg-weak-50 focus-visible:focus-ring')}>
              {body}
            </button>
          ) : rowHref ? (
            <Link {...mark} to={rowHref(original)} className={cn(card, 'hover:bg-bg-weak-50 active:bg-bg-weak-50 focus-visible:focus-ring')}>
              {body}
            </Link>
          ) : (
            <div {...mark} className={card}>
              {body}
            </div>
          )}
          {menuColumn && (
            // A fixed slot, so a card whose row has no menu (the registering owner) lines up with the others.
            <div className='flex w-6 shrink-0 justify-center'>
              <RowMenu column={menuColumn} row={original} label={nameOf(original)} />
            </div>
          )}
        </li>
        {depth !== null && children(original, depth, 'list')}
      </Fragment>
    );
  }

  return (
    <div ref={region} tabIndex={-1} className='flex flex-col gap-3 outline-none' aria-busy={current.isFetching || undefined}>
      <div className='flex justify-end max-md:hidden'>
        <ColumnsMenu columns={columns} hidden={hidden} onToggle={toggleColumn} />
      </div>
      {selectable && (
        // Says the count when ticking starts; the bar's own count is not live, since it appears with it.
        <p className='sr-only' aria-live='polite'>
          {tickedRows.length > 0 ? t('table.bulk.count', { count: tickedRows.length }) : ''}
        </p>
      )}
      <div className={cn('flex flex-col gap-3', bulkBar && 'pb-16')}>
        <Table.Root aria-label={t(caption)} className='max-md:hidden'>
          <Table.Header>
            {table.getHeaderGroups().map((group) => (
              <tr key={group.id}>
                {selectable && (
                  <Table.Head className='w-10'>
                    <Checkbox.Root
                      aria-label={t('table.selectPage')}
                      checked={allTicked ? true : tickedRows.length > 0 ? 'indeterminate' : false}
                      onCheckedChange={() => tick(allTicked ? [] : rows.map((row) => row.id))}
                    />
                  </Table.Head>
                )}
                {group.headers.map((h) => {
                  const column = byKey.get(h.column.id)!;
                  const sorted = h.column.getIsSorted();
                  return (
                    <Table.Head
                      key={h.id}
                      scope='col'
                      aria-sort={sorted ? (sorted === 'asc' ? 'ascending' : 'descending') : undefined}
                      className={cn('whitespace-nowrap', column.width && WIDTH[column.width], column.truncate && 'min-w-32', column.type === 'actions' && 'w-12')}
                    >
                      {column.type === 'actions' ? (
                        <span className='sr-only'>{t(column.header)}</span>
                      ) : h.column.getCanSort() ? (
                        <button
                          type='button'
                          onClick={h.column.getToggleSortingHandler()}
                          className={cn('inline-flex items-center gap-1 rounded hover:text-text-strong-950 focus-visible:focus-ring', sorted && 'text-text-strong-950')}
                        >
                          {header(column)}
                          {sorted === 'asc' ? (
                            <RiArrowUpSLine className='size-4' aria-hidden />
                          ) : sorted === 'desc' ? (
                            <RiArrowDownSLine className='size-4' aria-hidden />
                          ) : (
                            <RiExpandUpDownLine className='size-4 text-text-soft-400' aria-hidden />
                          )}
                        </button>
                      ) : (
                        header(column)
                      )}
                    </Table.Head>
                  );
                })}
              </tr>
            ))}
          </Table.Header>
          <Table.Body spacing={4}>
            {edges.before && edgeRow(edges.before, 'before')}
            {rows.map((row) => tableRow(row.original, treeOn ? 0 : null))}
            {edges.after && edgeRow(edges.after, 'after')}
            {topMore('table')}
          </Table.Body>
          {sums && (
            <tfoot>
              {/* The ledger's double rule above the totals row: the figures as the API gave them, for the whole filter. */}
              <tr className='border-t-[3px] border-double border-stroke-sub-300'>
                {selectable && <td />}
                {visible.map((column, index) => (
                  <td key={column.key} className='h-11 px-3 text-start text-label-sm whitespace-nowrap text-text-strong-950'>
                    {summed(column) ? <Amount value={sums[column.key]!} currency={base} withCode={false} /> : index === labelAt && t('table.totals')}
                  </td>
                ))}
              </tr>
            </tfoot>
          )}
        </Table.Root>

        <ul aria-label={t(caption)} className='flex flex-col gap-2 md:hidden'>
          {edges.before && edgeItem(edges.before, 'before')}
          {rows.map((row) => phoneItem(row.original, treeOn ? 0 : null))}
          {edges.after && edgeItem(edges.after, 'after')}
          {topMore('list')}
          {sums && (
            <li className='flex flex-col gap-1 border-t-[3px] border-double border-stroke-sub-300 px-3 pt-2'>
              <span className='text-label-sm text-text-strong-950'>{t('table.totals')}</span>
              {shown
                .filter(summed)
                .map((column) => (
                  <span key={column.key} className='flex items-baseline justify-between gap-3 text-paragraph-sm text-text-sub-600'>
                    <span>{header(column)}</span>
                    <span className='text-label-sm text-text-strong-950'>
                      <Amount value={sums[column.key]!} currency={base} withCode={false} />
                    </span>
                  </span>
                ))}
            </li>
          )}
        </ul>
      </div>

      {expand && (
        <Drawer.Root open={sheet !== null} onOpenChange={(on) => !on && setSheet(null)}>
          <Drawer.Content aria-describedby={undefined}>
            <Drawer.Header>
              <Drawer.Title>{sheet && expand.title(sheet)}</Drawer.Title>
            </Drawer.Header>
            <Drawer.Body className='px-5 pb-5'>{sheet && view(sheet)}</Drawer.Body>
          </Drawer.Content>
        </Drawer.Root>
      )}

      {bulkBar}

      {paged && (
        <Pager
          page={page}
          perPage={pagination.pageSize}
          total={meta!.total}
          onPage={(n) => table.setPageIndex(n - 1)}
          onPerPage={(n) => setPagination({ pageIndex: 0, pageSize: n })}
        />
      )}
    </div>
  );
}
