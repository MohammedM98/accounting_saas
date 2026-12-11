import { useTranslation } from 'react-i18next';
import { StatsStrip, type StatFigure } from '@/components/shared/layout/stats-strip';
import { BASE_PLACES } from '@/components/shared/data-table/columns';
import { formatMoney } from '@/lib/money';
import type { LedgerMeta, Side } from './api';

// The account strip of S2-09 part 3: the account's code, name and type, then its four figures as the
// API gave them (opening balance, period debit, period credit, closing balance), each in the base
// currency, the balances with their side. On a phone the four figures sit in two rows (StatsStrip).

export function AccountStrip({ meta }: { meta: LedgerMeta }) {
  const { t } = useTranslation();
  const places = BASE_PLACES[meta.currency_code] ?? 4;
  const unit = meta.currency_code;
  const side = (value: Side) => (value ? t(`reports.sides.${value}`) : undefined);
  const figures: StatFigure[] = [
    { key: 'opening', label: t('reports.ledger.strip.opening'), value: formatMoney(meta.opening_balance, places), unit, note: side(meta.opening_side) },
    { key: 'debit', label: t('reports.ledger.strip.debit'), value: formatMoney(meta.period_debit, places), unit },
    { key: 'credit', label: t('reports.ledger.strip.credit'), value: formatMoney(meta.period_credit, places), unit },
    { key: 'closing', label: t('reports.ledger.strip.closing'), value: formatMoney(meta.closing_balance, places), unit, note: side(meta.closing_side) },
  ];
  const type = t(`accounts.types.${meta.account.type}`);
  return (
    <StatsStrip
      label={t('reports.ledger.strip.label')}
      title={{
        main: (
          <>
            <bdi dir='ltr'>{meta.account.code}</bdi>
            <span>{meta.account.name_ar}</span>
          </>
        ),
        note: meta.account.is_group ? t('reports.ledger.groupType', { type }) : type,
      }}
      figures={figures}
    />
  );
}
