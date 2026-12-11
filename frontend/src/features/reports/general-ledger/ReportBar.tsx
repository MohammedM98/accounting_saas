import { useEffect, useId } from 'react';
import { useTranslation } from 'react-i18next';
import { EntityPicker, type Entity } from '@/components/shared/entity-picker';
import type { QuickRange } from '@/components/shared/filter-bar';
import { ReportBar, ReportField, type ReportChoices } from '@/components/shared/report-bar';

// The ledger's report bar (S2-09 part 1): the bar every report copies, with the cost center, then
// this report's own field, the account (required; a group takes its final accounts). The partner
// filter joins with the partners (PK-06, as GeneralLedgerRequest says). Before an account is chosen
// the focus waits in its picker (part 4).

export type LedgerChoices = ReportChoices & { account_id: string };

type Props = {
  value: LedgerChoices;
  onChange: (next: Partial<LedgerChoices>) => void;
  quick: Record<QuickRange, { from: string; to: string } | null>;
  branches: { id: number; name: string }[];
  errors: Partial<Record<keyof LedgerChoices, string>>;
};

export function LedgerBar({ value, onChange, quick, branches, errors }: Props) {
  const { t } = useTranslation();
  const id = useId();
  const accountId = `${id}-account`;
  const noAccount = !value.account_id;
  useEffect(() => {
    if (noAccount) document.getElementById(accountId)?.focus();
  }, [noAccount, accountId]);

  return (
    <ReportBar value={value} onChange={onChange} quick={quick} branches={branches} errors={errors} costCenter>
      <ReportField id={accountId} label={t('reports.ledger.account')} error={errors.account_id} wide>
        <EntityPicker<Entity & Record<string, unknown>>
          id={accountId}
          size='small'
          placeholder={t('reports.ledger.accountHint')}
          endpoint='/api/v1/accounts'
          display={{ code: 'code', name: 'name_ar' }}
          value={value.account_id || null}
          onChange={(account) => onChange({ account_id: account ? String(account.id) : '' })}
          required
          aria-invalid={errors.account_id ? true : undefined}
          aria-describedby={errors.account_id ? `${accountId}-error` : undefined}
        />
      </ReportField>
    </ReportBar>
  );
}
