import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { DocText } from '@/components/shared/doc-text';
import type { RowViewLine, RowViewFact } from './columns';

// A row's own view, opened under it (DataTable's `expand`, S1-13's before and after): the row's values
// line by line in two columns side by side, then its facts (the browser). The screen gives the
// values; the look lives here, so every view of a row reads the same.

export function RowView({ label, columns, lines, facts, empty }: { label: string; columns: [string, string, string]; lines: RowViewLine[]; facts: RowViewFact[]; empty: string }) {
  const { t } = useTranslation();
  return (
    <section aria-label={t(label)} className='flex flex-col gap-4 text-paragraph-sm whitespace-normal text-text-sub-600'>
      {lines.length === 0 ? (
        <p>{t(empty)}</p>
      ) : (
        <table className='w-full table-fixed'>
          <thead>
            <tr>
              {columns.map((column, index) => (
                <th key={column} scope='col' className={index === 0 ? 'w-1/4 pb-2 text-start font-normal text-text-soft-400' : 'pb-2 text-start font-normal text-text-soft-400'}>
                  {t(column)}
                </th>
              ))}
            </tr>
          </thead>
          <tbody>
            {lines.map((line) => (
              <tr key={line.key} className='border-t border-stroke-soft-200 align-top'>
                <th scope='row' className='py-2 pe-3 text-start font-normal'>
                  {line.label}
                </th>
                {line.values.map((value, index) => (
                  <td key={index} className='py-2 pe-3 break-words text-text-strong-950'>
                    <DocText>{value ?? <span className='text-text-soft-400'>—</span>}</DocText>
                  </td>
                ))}
              </tr>
            ))}
          </tbody>
        </table>
      )}
      {facts.length > 0 && (
        <dl className='flex flex-col gap-1'>
          {facts.map((fact) => (
            <div key={fact.label} className='flex flex-wrap gap-x-3'>
              <dt className='text-text-soft-400'>{t(fact.label)}</dt>
              <dd className='min-w-0 break-words text-text-strong-950'>
                {fact.value === null ? (
                  <span className='text-text-soft-400'>—</span>
                ) : fact.href ? (
                  <Link to={fact.href} className='rounded underline-offset-4 hover:underline focus-visible:focus-ring'>
                    <bdi dir={fact.ltr ? 'ltr' : undefined}>{fact.value}</bdi>
                  </Link>
                ) : (
                  <bdi dir={fact.ltr ? 'ltr' : undefined}>{fact.value}</bdi>
                )}
              </dd>
            </div>
          ))}
        </dl>
      )}
    </section>
  );
}
