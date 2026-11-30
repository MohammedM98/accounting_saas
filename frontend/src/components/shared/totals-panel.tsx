import { RiCheckLine } from '@remixicon/react';
import { useTranslation } from 'react-i18next';
import { formatMoney, type Money } from '@/lib/money';
import { cn } from '@/utils/cn';
import type { Currency } from './money-input';

// The totals of a document or a report (ui-prompts UI-4): what the API gives, as it gives it. The
// panel adds nothing, compares nothing and never decides from an amount: the difference row turns
// to the error colour with "غير متوازن" only when the API's own flag says so (the preview's
// `balanced`, a report's own flag). Amounts sit in one column flush right, so the decimal points
// line up; the currency is named once, over that column, unless the rows differ.

export type TotalsRow = {
  /** A translation key or an already-translated label. */
  label: string;
  /** The API's string; null is shown as "—". */
  amount: Money | null;
  currency: Currency;
  /** `total`: under the ledger's double rule, in the label weight. `difference`: the balance that should be zero. */
  emphasis?: 'total' | 'difference';
};

export type TotalsPanelProps = {
  /** What the panel holds, read by screen readers: "مجاميع القيد". */
  caption: string;
  rows: TotalsRow[];
  /** From the API. False shows the difference row in the error colour with its word; true says "متوازن". */
  balanced?: boolean;
};

export function TotalsPanel({ caption, rows, balanced }: TotalsPanelProps) {
  const { t, i18n } = useTranslation();
  // A key is translated; an already-translated label is shown as it is (i18next would split it at `:` or `.`).
  const text = (label: string) => (i18n.exists(label) ? t(label) : label);
  const code = rows[0]?.currency.code;
  const oneCurrency = rows.every((row) => row.currency.code === code);

  return (
    // Announced politely when the preview's figures change (ui-prompts UI-4).
    <div aria-live='polite' data-print='totals'>
      <div role='group' aria-label={text(caption)} className='grid grid-cols-[1fr_auto] gap-x-6 rounded-xl bg-bg-weak-50 px-4 py-3 ring-1 ring-stroke-soft-200 ring-inset'>
        {oneCurrency && code && (
          // The currency, once, over the column of amounts.
          <p className='col-start-2 pb-1 text-start text-paragraph-xs text-text-sub-600'>
            <span dir='ltr'>{code}</span>
          </p>
        )}
        <dl className='col-span-2 grid grid-cols-subgrid'>
          {rows.map((row, i) => {
            const unbalanced = row.emphasis === 'difference' && balanced === false;
            // The double rule opens the totals: above the first of a run of totals rows.
            const opensTotals = row.emphasis === 'total' && i > 0 && rows[i - 1]!.emphasis !== 'total';
            const tone = unbalanced ? 'text-error-base' : row.emphasis === 'difference' ? 'text-text-sub-600' : row.emphasis === 'total' ? 'text-text-strong-950' : 'text-text-sub-600';
            return (
              <div
                key={`${row.label}-${i}`}
                data-row
                className={cn(
                  'col-span-2 grid grid-cols-subgrid items-baseline py-1.5',
                  opensTotals && 'mt-1.5 border-t-[3px] border-double border-stroke-sub-300 pt-2.5',
                  row.emphasis === 'difference' && i > 0 && 'mt-1.5 border-t border-stroke-soft-200 pt-2.5',
                )}
              >
                <dt className={cn('flex flex-wrap items-baseline gap-x-2', row.emphasis ? 'text-label-sm' : 'text-paragraph-sm', tone, 'transition-colors duration-200 motion-reduce:transition-none')}>
                  {text(row.label)}
                  {unbalanced && (
                    <>
                      <span aria-hidden>·</span>
                      <span>{t('totals.unbalanced')}</span>
                    </>
                  )}
                  {row.emphasis === 'difference' && balanced === true && (
                    <span className='flex items-center gap-1 text-paragraph-xs text-text-sub-600'>
                      <RiCheckLine aria-hidden className='size-3.5 shrink-0 text-success-base' />
                      {t('totals.balanced')}
                    </span>
                  )}
                </dt>
                <dd className='text-start'>
                  {row.amount === null ? (
                    <span className='text-text-soft-400'>—</span>
                  ) : (
                    <span dir='ltr' className='inline-flex items-baseline gap-1'>
                      {!oneCurrency && <span className='text-paragraph-xs text-text-sub-600'>{row.currency.code}</span>}
                      <span dir='ltr' className={cn('num', row.emphasis ? 'text-label-sm' : 'text-paragraph-sm', tone, 'transition-colors duration-200 motion-reduce:transition-none')}>
                        {formatMoney(row.amount, row.currency.decimal_places)}
                      </span>
                    </span>
                  )}
                </dd>
              </div>
            );
          })}
        </dl>
      </div>
    </div>
  );
}
