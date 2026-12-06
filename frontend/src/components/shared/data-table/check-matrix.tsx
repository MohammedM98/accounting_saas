import { RiCheckLine } from '@remixicon/react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import * as Table from '@/components/ui/table';
import { cn } from '@/utils/cn';
import { cellClass } from './cells';

// The read-only yes/no matrix (S1-10, PK-02-P4-08, decision 61): rows grouped under headings, a column per subject,
// each cell "نعم" with a check or "—", so the meaning never rests on the icon alone. On a phone it
// becomes one card per column listing the rows that read "نعم", under the same headings. It reads no
// data and holds no state: the screen gives the words and the answers.

export type MatrixColumn = {
  key: string | number;
  title: string;
  /** Under the title, in the header and on the card: a count or a link. */
  extra?: ReactNode;
};

export type MatrixGroup = {
  key: string;
  title: string;
  /** `cells` has one answer per column, in the columns' order. */
  rows: { key: string; label: string; cells: boolean[] }[];
};

export type CheckMatrixProps = {
  /** The table's accessible name. */
  label: string;
  /** The header of the row labels' column. */
  rowHeader: string;
  columns: MatrixColumn[];
  groups: MatrixGroup[];
};

function Answer({ yes }: { yes: boolean }) {
  const { t } = useTranslation();
  return yes ? (
    <span className='inline-flex items-center gap-1.5 text-text-strong-950'>
      <RiCheckLine className='size-4 shrink-0 text-text-sub-600' aria-hidden />
      {t('foundations.matrix.yes')}
    </span>
  ) : (
    <span>
      <span aria-hidden>—</span>
      <span className='sr-only'>{t('foundations.matrix.no')}</span>
    </span>
  );
}

export function CheckMatrix({ label, rowHeader, columns, groups }: CheckMatrixProps) {
  const { t } = useTranslation();
  return (
    <>
      <Table.Root aria-label={label} className='max-md:hidden'>
        <Table.Header>
          <tr>
            <Table.Head scope='col' className='align-top'>
              {rowHeader}
            </Table.Head>
            {columns.map((column) => (
              <Table.Head key={column.key} scope='col' className='w-32 align-top'>
                <span className='flex flex-col gap-0.5'>
                  <span className='text-label-sm text-text-strong-950'>
                    <bdi>{column.title}</bdi>
                  </span>
                  {column.extra}
                </span>
              </Table.Head>
            ))}
          </tr>
        </Table.Header>
        {groups.map((group, index) => (
          <Table.Body key={group.key} spacing={index === 0 ? 8 : 24}>
            <tr>
              <th scope='rowgroup' colSpan={columns.length + 1} className='h-8 px-3 pb-1 text-start align-bottom text-label-xs text-text-sub-600'>
                {group.title}
              </th>
            </tr>
            {group.rows.map((row) => (
              <Table.Row key={row.key}>
                <th scope='row' className={cn(cellClass, 'px-3 font-normal whitespace-normal text-text-strong-950')}>
                  {row.label}
                </th>
                {row.cells.map((yes, column) => (
                  <Table.Cell key={column} className={cellClass}>
                    <Answer yes={yes} />
                  </Table.Cell>
                ))}
              </Table.Row>
            ))}
          </Table.Body>
        ))}
      </Table.Root>
      <div className='flex flex-col gap-3 md:hidden'>
        {columns.map((column, index) => (
          <section key={column.key} aria-labelledby={`matrix-${column.key}`} className='flex flex-col gap-3 rounded-xl p-4 ring-1 ring-stroke-soft-200 ring-inset'>
            <div className='flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1'>
              <h2 id={`matrix-${column.key}`} className='text-label-md text-text-strong-950'>
                <bdi>{column.title}</bdi>
              </h2>
              {column.extra && <span className='text-paragraph-sm text-text-sub-600'>{column.extra}</span>}
            </div>
            {groups.every((group) => group.rows.every((row) => !row.cells[index])) && <p className='text-paragraph-sm text-text-sub-600'>{t('foundations.matrix.none')}</p>}
            {groups.map((group) => {
              const held = group.rows.filter((row) => row.cells[index]);
              return held.length === 0 ? null : (
                <div key={group.key} className='flex flex-col gap-1'>
                  <h3 className='text-label-xs text-text-sub-600'>{group.title}</h3>
                  <ul className='flex flex-col gap-1 text-paragraph-sm text-text-strong-950'>
                    {held.map((row) => (
                      <li key={row.key} className='flex items-center gap-1.5'>
                        <RiCheckLine className='size-4 shrink-0 text-text-sub-600' aria-hidden />
                        {row.label}
                      </li>
                    ))}
                  </ul>
                </div>
              );
            })}
          </section>
        ))}
      </div>
    </>
  );
}
