import type { ReactNode } from 'react';
import { DocText } from '@/components/shared/doc-text';
import * as Table from '@/components/ui/table';

// A short read-only table whose rows came whole inside a page's own answer (S5-01's plans and history),
// so there is nothing to page, sort or fetch: DataTable reads its own endpoint, this only draws. A table
// from md; below it one card a row, the first column as the card's title and the rest as label and value.
// The rows arrive in the server's order.

export type WholeColumn<Row> = {
  key: string;
  header: string;
  cell: (row: Row) => ReactNode;
  /** A date, number or amount: tabular figures, left to right. */
  numeric?: boolean;
};

export function WholeTable<Row extends { id: number | string }>({ label, columns, rows, empty }: { label: string; columns: WholeColumn<Row>[]; rows: Row[]; empty: string }) {
  if (rows.length === 0) return <p className='text-paragraph-sm text-text-sub-600'>{empty}</p>;
  const [lead, ...rest] = columns;
  return (
    <>
      <Table.Root aria-label={label} className='max-md:hidden'>
        <Table.Header>
          <tr>
            {columns.map((column) => (
              <Table.Head key={column.key} scope='col' className='whitespace-nowrap'>
                {column.header}
              </Table.Head>
            ))}
          </tr>
        </Table.Header>
        <Table.Body spacing={4}>
          {rows.map((row) => (
            <Table.Row key={row.id}>
              {columns.map((column) => (
                <Table.Cell key={column.key} className='whitespace-nowrap'>
                  {column.numeric ? <bdi className='num'>{column.cell(row)}</bdi> : column.cell(row)}
                </Table.Cell>
              ))}
            </Table.Row>
          ))}
        </Table.Body>
      </Table.Root>
      <ul aria-label={label} className='flex flex-col gap-2 md:hidden'>
        {rows.map((row) => (
          <li key={row.id} className='flex flex-col gap-2 rounded-xl p-3 ring-1 ring-stroke-soft-200 ring-inset'>
            {lead && <span className='text-label-sm text-text-strong-950'>{lead.cell(row)}</span>}
            <dl className='grid grid-cols-2 gap-x-3 gap-y-1.5'>
              {rest.map((column) => (
                <div key={column.key} className='flex min-w-0 flex-col'>
                  <dt className='text-paragraph-xs text-text-sub-600'>{column.header}</dt>
                  <dd className='text-paragraph-sm text-text-strong-950'>{column.numeric ? <bdi className='num'>{column.cell(row)}</bdi> : <DocText>{column.cell(row)}</DocText>}</dd>
                </div>
              ))}
            </dl>
          </li>
        ))}
      </ul>
    </>
  );
}
