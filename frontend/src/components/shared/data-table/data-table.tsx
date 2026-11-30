import { RiArrowDownSLine, RiArrowUpSLine, RiExpandUpDownLine } from '@remixicon/react';
import {
  rowPaginationFeature,
  rowSortingFeature,
  tableFeatures,
  useTable,
  type ColumnDef,
  type PaginationState,
  type SortingState,
} from '@tanstack/react-table';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { useMemo, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate } from 'react-router';
import { StateBlock } from '@/components/shared/state-block';
import { StatusBadge } from '@/components/shared/status-badge';
import * as Table from '@/components/ui/table';
import { api } from '@/lib/api';
import { formatDate } from '@/lib/date';
import { formatMoney, type Money } from '@/lib/money';
import { useMe } from '@/lib/permissions';
import { cn } from '@/utils/cn';
import { BASE_PLACES, listQuery, valueAt, WIDTH, type Column, type Currency, type DataSource, type ListAnswer } from './columns';
import { Pager, PER_PAGE } from './pager';

// DataTable, part 1 (conventions C6 "Tables", ui-prompts UI-4): AlignUI's table.tsx driven by
// TanStack Table in manual mode. The server sorts and pages (C4: page, per_page, sort) and returns
// meta.total; the browser never sorts, pages or adds up rows. A screen passes a column list and a
// data source and styles nothing. The checkbox column, the bulk bar, row actions, the totals row
// and the choice of columns are part 2 (PK-00-P4-16).

export type { Column, ColumnType, DataSource } from './columns';

export type DataTableProps<Row> = {
  /** Translation key; names the table for screen readers and the phone's card list. */
  caption: string;
  columns: Column<Row>[];
  source: DataSource;
  perPage?: (typeof PER_PAGE)[number];
  /** The server's sort when the list opens: 'name', or '-invoice_date' for descending. Read once, on mount, as `perPage` is. */
  defaultSort?: string;
  /** Opens the row's document; the row is then a link (click or Enter). */
  rowHref?: (row: Row) => string;
  /** Translation key of the text, and the next action. */
  empty: { text: string; action?: ReactNode };
};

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

/** `inLink`: the cell sits inside the row's own link (a phone card), so its link shows as text. */
function CellValue<Row>({ column, row, base, inLink = false }: { column: Column<Row>; row: Row; base: Currency; inLink?: boolean }) {
  const value = valueAt(row, column.key);
  if (column.type === 'actions') return null; // The row menu: PK-00-P4-16.
  if (value === null || value === '') return <span className='text-text-soft-400'>—</span>;
  if (column.type === 'money') {
    const perRow = typeof column.currency === 'function' ? column.currency(row) : null;
    return <Amount value={value as Money} currency={perRow ?? base} withCode={perRow !== null} />;
  }
  if (column.type === 'date') return <span className='num'>{formatDate(value as string)}</span>;
  if (column.type === 'status' && column.status) return <StatusBadge kind={column.status} state={value as never} />;
  const text = column.type === 'code' ? (
    <bdi dir='ltr' className='num text-text-strong-950'>
      {String(value)}
    </bdi>
  ) : (
    <bdi className='text-text-strong-950'>{String(value)}</bdi>
  );
  if (!column.href || inLink) return text;
  return (
    <Link to={column.href(row)} onClick={(event) => event.stopPropagation()} className='rounded underline-offset-4 hover:underline focus-visible:focus-ring'>
      {text}
    </Link>
  );
}

// Rows of 44 px with a hairline under each (R1, region 4; the density tokens of ui-references).
const cellClass = 'h-11 rounded-none border-b border-stroke-soft-200 py-0 text-start whitespace-nowrap text-paragraph-sm text-text-sub-600';

export function DataTable<Row extends { id: number | string }>({ caption, columns, source, perPage = 25, defaultSort, rowHref, empty }: DataTableProps<Row>) {
  const { t } = useTranslation();
  const navigate = useNavigate();
  const [sorting, setSorting] = useState<SortingState>(() => toSorting(defaultSort));
  const [pagination, setPagination] = useState<PaginationState>({ pageIndex: 0, pageSize: perPage });
  const sort = toSort(sorting);

  // A money column with no currency is in the base currency.
  const needsBase = columns.some((c) => c.type === 'money' && typeof c.currency !== 'function');
  const me = useMe();
  const code = me.data?.company?.base_currency_code;
  // Every company's base currency is one of the three it is created with; an unknown one shows the API's four places.
  const base: Currency = { code: code ?? '', decimal_places: (code ? BASE_PLACES[code] : undefined) ?? 4 };

  const list = useQuery({
    queryKey: [...source.queryKey, source.params ?? {}, { page: pagination.pageIndex + 1, perPage: pagination.pageSize, sort }],
    queryFn: () => api.get<ListAnswer<Row>>(`${source.endpoint}?${listQuery(pagination.pageIndex + 1, pagination.pageSize, sort, source.params)}`),
    placeholderData: keepPreviousData,
  });

  const byKey = useMemo(() => new Map(columns.map((c) => [c.key, c])), [columns]);
  const columnDefs = useMemo<ColumnDef<typeof features, Row>[]>(
    () =>
      columns.map((column) => ({
        id: column.key,
        accessorFn: (row: Row) => valueAt(row, column.key),
        header: column.header,
        enableSorting: Boolean(column.sortable),
        sortDescFirst: false,
      })),
    [columns],
  );

  const table = useTable({
    features,
    columns: columnDefs,
    data: list.data?.data ?? [],
    getRowId: (row) => String(row.id),
    manualSorting: true,
    manualPagination: true,
    enableMultiSort: false,
    enableSortingRemoval: false,
    rowCount: list.data?.meta.total ?? 0,
    state: { sorting, pagination },
    // A new sort starts again from the first page.
    onSortingChange: (updater) => {
      setSorting(updater);
      setPagination((p) => ({ ...p, pageIndex: 0 }));
    },
    onPaginationChange: setPagination,
  });

  // A page past the end (rows were removed meanwhile): back to the last page there is.
  const answered = list.data?.meta;
  const last = answered ? Math.max(1, Math.ceil(answered.total / answered.per_page)) : 1;
  if (answered && answered.page > last && pagination.pageIndex === answered.page - 1) setPagination({ ...pagination, pageIndex: last - 1 });

  if (list.isPending || (needsBase && me.isPending)) return <StateBlock state='loading' shape='list' />;
  // Also when a later page, sort or size fails: the old rows would otherwise stay as if nothing happened.
  const failed = list.isError ? list : needsBase && me.isError ? me : null;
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
  const answer = list.data!;
  if (answer.meta.total === 0) return <StateBlock state='empty' text={t(empty.text)} action={empty.action} />;

  const rows = table.getRowModel().rows;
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
  // The phone's card: the first three columns and the first amount.
  const shown = columns.filter((c) => c.type !== 'actions');
  const amount = shown.slice(3).find((c) => c.type === 'money');
  const open = (row: Row) => rowHref && void navigate(rowHref(row));

  return (
    <div className='flex flex-col gap-3' aria-busy={list.isFetching || undefined}>
      <Table.Root aria-label={t(caption)} className='max-md:hidden'>
        <Table.Header>
          {table.getHeaderGroups().map((group) => (
            <tr key={group.id}>
              {group.headers.map((h) => {
                const column = byKey.get(h.column.id)!;
                const sorted = h.column.getIsSorted();
                return (
                  <Table.Head
                    key={h.id}
                    scope='col'
                    aria-sort={sorted ? (sorted === 'asc' ? 'ascending' : 'descending') : undefined}
                    className={cn('whitespace-nowrap', column.width && WIDTH[column.width])}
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
          {rows.map((row) => (
            <Table.Row
              key={row.id}
              tabIndex={rowHref ? 0 : undefined}
              onClick={rowHref ? () => open(row.original) : undefined}
              onKeyDown={rowHref ? (event) => event.key === 'Enter' && event.target === event.currentTarget && open(row.original) : undefined}
              className={cn(rowHref && 'cursor-pointer focus-visible:focus-ring')}
            >
              {row.getAllCells().map((cell) => {
                const column = byKey.get(cell.column.id)!;
                return (
                  <Table.Cell key={cell.id} data-type={column.type} className={cellClass}>
                    <CellValue column={column} row={row.original} base={base} />
                  </Table.Cell>
                );
              })}
            </Table.Row>
          ))}
        </Table.Body>
      </Table.Root>

      <ul aria-label={t(caption)} className='flex flex-col gap-2 md:hidden'>
        {rows.map((row) => {
          const [first, ...rest] = shown.slice(0, 3);
          const inLink = Boolean(rowHref);
          const body = (
            <>
              <div className='flex items-baseline justify-between gap-3'>
                {first && (
                  <span className='min-w-0 truncate text-label-sm'>
                    <CellValue column={first} row={row.original} base={base} inLink={inLink} />
                  </span>
                )}
                {amount && (
                  <span className='text-label-sm text-text-strong-950'>
                    <CellValue column={amount} row={row.original} base={base} inLink={inLink} />
                  </span>
                )}
              </div>
              <div className='flex flex-wrap items-center gap-x-3 gap-y-1 text-paragraph-sm text-text-sub-600'>
                {rest.map((column) => (
                  <span key={column.key}>
                    <CellValue column={column} row={row.original} base={base} inLink={inLink} />
                  </span>
                ))}
              </div>
            </>
          );
          const card = 'flex flex-col gap-1.5 rounded-xl p-3 ring-1 ring-stroke-soft-200 ring-inset';
          return (
            <li key={row.id}>
              {rowHref ? (
                <Link to={rowHref(row.original)} className={cn(card, 'hover:bg-bg-weak-50 focus-visible:focus-ring')}>
                  {body}
                </Link>
              ) : (
                <div className={card}>{body}</div>
              )}
            </li>
          );
        })}
      </ul>

      <Pager
        page={pagination.pageIndex + 1}
        perPage={pagination.pageSize}
        total={answer.meta.total}
        onPage={(n) => table.setPageIndex(n - 1)}
        onPerPage={(n) => setPagination({ pageIndex: 0, pageSize: n })}
      />
    </div>
  );
}
