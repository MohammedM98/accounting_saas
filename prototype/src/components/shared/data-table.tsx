import * as React from 'react';
import { RiArrowDownSLine, RiArrowUpSLine } from '@remixicon/react';

import * as Checkbox from '@/components/ui/checkbox';
import * as Table from '@/components/ui/table';
import { formatDate, formatMoney } from '@/lib/format';
import { cn } from '@/utils/cn';

// A screen passes a column list and rows; alignment, number formatting, sorting,
// selection and the totals row live here so every table behaves the same.
export type Column<Row> = {
  key: keyof Row & string;
  header: string;
  type: 'text' | 'code' | 'date' | 'money' | 'custom';
  sortable?: boolean;
  width?: string;
  render?: (row: Row) => React.ReactNode;
};

type Props<Row extends { id: number }> = {
  caption: string;
  columns: Column<Row>[];
  rows: Row[];
  selected: Set<number>;
  onSelectedChange: (next: Set<number>) => void;
  onRowOpen: (row: Row) => void;
  rowActions?: (row: Row) => React.ReactNode;
  totals?: Partial<Record<keyof Row & string, string>>;
  totalsLabel?: string;
};

export function DataTable<Row extends { id: number }>({
  caption, columns, rows, selected, onSelectedChange, onRowOpen, rowActions, totals, totalsLabel,
}: Props<Row>) {
  const [sort, setSort] = React.useState<{ key: string; dir: 'asc' | 'desc' } | null>(null);

  const sorted = React.useMemo(() => {
    if (!sort) return rows;
    const column = columns.find((c) => c.key === sort.key);
    const value = (row: Row) => {
      const raw = row[sort.key as keyof Row];
      return column?.type === 'money' ? Number(raw) : String(raw ?? '');
    };
    return [...rows].sort((a, b) => {
      const x = value(a), y = value(b);
      const order = typeof x === 'number' && typeof y === 'number' ? x - y : String(x).localeCompare(String(y));
      return sort.dir === 'asc' ? order : -order;
    });
  }, [rows, sort, columns]);

  const all = rows.length > 0 && rows.every((r) => selected.has(r.id));
  const some = rows.some((r) => selected.has(r.id));
  const toggleAll = () => onSelectedChange(all ? new Set() : new Set(rows.map((r) => r.id)));
  const toggle = (id: number) => {
    const next = new Set(selected);
    next.has(id) ? next.delete(id) : next.add(id);
    onSelectedChange(next);
  };

  const cell = (row: Row, column: Column<Row>) => {
    const raw = row[column.key];
    if (column.render) return column.render(row);
    if (raw === null || raw === undefined || raw === '') return <span className='text-text-soft-400'>—</span>;
    if (column.type === 'money') return <span className='num'>{formatMoney(String(raw))}</span>;
    if (column.type === 'date') return <span className='num'>{formatDate(String(raw))}</span>;
    if (column.type === 'code') return <span className='num text-label-sm'>{String(raw)}</span>;
    return <bdi>{String(raw)}</bdi>;
  };

  return (
    <Table.Root className='relative rounded-xl ring-1 ring-inset ring-stroke-soft-200 [&_th:first-child]:rounded-es-none [&_th:last-child]:rounded-ee-none [&_th]:rounded-none'>
      <caption className='sr-only'>{caption}</caption>
      <Table.Header>
        <Table.Row>
          <Table.Head className='w-10'>
            <Checkbox.Root
              checked={all ? true : some ? 'indeterminate' : false}
              onCheckedChange={toggleAll}
              aria-label='تحديد كل الصفوف'
            />
          </Table.Head>
          {columns.map((column) => {
            const active = sort?.key === column.key;
            return (
              <Table.Head
                key={column.key}
                scope='col'
                style={{ width: column.width }}
                className='whitespace-nowrap font-normal'
                aria-sort={active ? (sort!.dir === 'asc' ? 'ascending' : 'descending') : undefined}
              >
                {column.sortable ? (
                  <button
                    type='button'
                    className={cn('inline-flex items-center gap-1 rounded hover:text-text-strong-950', active && 'text-text-strong-950')}
                    onClick={() => setSort(active && sort!.dir === 'asc' ? { key: column.key, dir: 'desc' } : { key: column.key, dir: 'asc' })}
                  >
                    {column.header}
                    {active && sort!.dir === 'desc'
                      ? <RiArrowDownSLine className='size-4' aria-hidden />
                      : <RiArrowUpSLine className={cn('size-4', !active && 'text-text-soft-400')} aria-hidden />}
                  </button>
                ) : column.header}
              </Table.Head>
            );
          })}
          {rowActions && <Table.Head className='w-10'><span className='sr-only'>إجراءات</span></Table.Head>}
        </Table.Row>
      </Table.Header>

      <Table.Body spacing={0}>
        {sorted.map((row) => {
          const isSelected = selected.has(row.id);
          return (
            <Table.Row
              key={row.id}
              data-selected={isSelected || undefined}
              onClick={() => onRowOpen(row)}
              className='cursor-pointer border-t border-stroke-soft-200'
            >
              <Table.Cell className={cn('relative h-11 py-0 transition-colors', isSelected ? 'bg-primary-alpha-10' : 'group-hover/row:bg-bg-weak-50')} onClick={(e) => e.stopPropagation()}>
                {isSelected && <span className='absolute inset-y-0 start-0 w-0.5 bg-primary-base' aria-hidden />}
                <Checkbox.Root checked={isSelected} onCheckedChange={() => toggle(row.id)} aria-label='تحديد الصف' />
              </Table.Cell>
              {columns.map((column) => (
                <Table.Cell
                  key={column.key}
                  className={cn(
                    'h-11 whitespace-nowrap py-0 text-paragraph-sm transition-colors',
                    isSelected ? 'bg-primary-alpha-10' : 'group-hover/row:bg-bg-weak-50',
                  )}
                >
                  {cell(row, column)}
                </Table.Cell>
              ))}
              {rowActions && (
                <Table.Cell className={cn('h-11 py-0 transition-colors', isSelected ? 'bg-primary-alpha-10' : 'group-hover/row:bg-bg-weak-50')} onClick={(e) => e.stopPropagation()}>
                  {rowActions(row)}
                </Table.Cell>
              )}
            </Table.Row>
          );
        })}
      </Table.Body>

      {totals && (
        <tfoot>
          {/* Double rule above totals: the ledger convention. */}
          <tr className='border-t-[3px] border-double border-stroke-sub-300 bg-bg-weak-50'>
            <td />
            {columns.map((column, i) => (
              <td key={column.key} className='h-11 whitespace-nowrap px-3 text-label-sm'>
                {totals[column.key] !== undefined
                  ? <span className='num'>{formatMoney(totals[column.key]!)}</span>
                  : i === 0 ? totalsLabel : null}
              </td>
            ))}
            {rowActions && <td />}
          </tr>
        </tfoot>
      )}
    </Table.Root>
  );
}
