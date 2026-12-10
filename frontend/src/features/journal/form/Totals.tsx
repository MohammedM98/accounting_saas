import { useTranslation } from 'react-i18next';
import type { Currency } from '@/components/shared/money-input';
import { TotalsPanel, type TotalsRow } from '@/components/shared/totals-panel';
import type { JournalPreview } from './api';

// The totals of S2-06 part 1.5, in the base currency, as the last preview gave them: total debit, total
// credit, the difference (before the rounding line, marked when the preview says the entry is not
// balanced), and the rounding line when the server adds one. Nothing is added or compared here.

export function EntryTotals({ preview, base }: { preview: JournalPreview | undefined; base: Currency }) {
  const { t } = useTranslation();
  const rounding = preview?.rounding_line;
  // The rounding line has one side; the other is zero.
  const roundingDebit = rounding && /[1-9]/.test(rounding.base_debit);
  const rows: TotalsRow[] = [
    { label: 'journal.form.totalDebit', amount: preview?.total_debit ?? null, currency: base, emphasis: 'total' },
    { label: 'journal.form.totalCredit', amount: preview?.total_credit ?? null, currency: base, emphasis: 'total' },
    { label: 'journal.form.difference', amount: preview?.difference ?? null, currency: base, emphasis: 'difference' },
  ];
  if (rounding) {
    rows.push({
      label: t('journal.form.roundingLine', { side: t(roundingDebit ? 'journal.form.debit' : 'journal.form.credit') }),
      amount: roundingDebit ? rounding.base_debit : rounding.base_credit,
      currency: base,
    });
  }
  return <TotalsPanel caption='journal.form.totals' rows={rows} balanced={preview?.balanced} />;
}
