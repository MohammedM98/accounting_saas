import { useEffect, useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { EntityPicker, useEntity, type Entity } from '@/components/shared/entity-picker';
import type { QuickRange } from '@/components/shared/filter-bar';
import { ReportBar, ReportField, type ReportChoices } from '@/components/shared/report-bar';

// The ledger's report bar (S2-09 part 1): the bar every report copies, with the cost center, then
// this report's own fields: the account (required; a group takes its final accounts) and, when it is a
// control account, the partner, from that account's parties (a switched-off one too: its movements
// stay). A partner the address names always shows, so no filter works unseen; another account drops it.
// Before an account is chosen the focus waits in its picker (part 4).

export type LedgerChoices = ReportChoices & { account_id: string; partner_id: string };

/** The account as the API gives it, with the flag that asks for a partner. */
type LedgerAccount = Entity & { code: string; name_ar: string; is_control: boolean };

const ACCOUNTS = '/api/v1/accounts';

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
  const partnerId = `${id}-partner`;
  const noAccount = !value.account_id;
  // The account picked here, else the address's, read once with the picker's own request.
  const [picked, setPicked] = useState<LedgerAccount | null>(null);
  const own = picked !== null && String(picked.id) === value.account_id ? picked : null;
  const read = useEntity<LedgerAccount>(ACCOUNTS, own || noAccount ? null : value.account_id);
  const account = own ?? read.data?.data;
  useEffect(() => {
    if (noAccount) document.getElementById(accountId)?.focus();
  }, [noAccount, accountId]);

  return (
    <ReportBar value={value} onChange={onChange} quick={quick} branches={branches} errors={errors} costCenter>
      <ReportField id={accountId} label={t('reports.ledger.account')} error={errors.account_id} wide>
        <EntityPicker<LedgerAccount>
          id={accountId}
          size='small'
          placeholder={t('reports.ledger.accountHint')}
          endpoint={ACCOUNTS}
          display={{ code: 'code', name: 'name_ar' }}
          value={value.account_id || null}
          onChange={(next) => {
            setPicked(next);
            const account_id = next ? String(next.id) : '';
            onChange(account_id === value.account_id ? { account_id } : { account_id, partner_id: '' });
          }}
          required
          aria-invalid={errors.account_id ? true : undefined}
          aria-describedby={errors.account_id ? `${accountId}-error` : undefined}
        />
      </ReportField>
      {(account?.is_control || value.partner_id) && (
        <ReportField id={partnerId} label={t('reports.ledger.partner')} error={errors.partner_id} wide>
          <EntityPicker<Entity & Record<string, unknown>>
            id={partnerId}
            size='small'
            placeholder={t('reports.ledger.partnerHint')}
            endpoint='/api/v1/partners'
            params={{ 'filter[control_account_id]': value.account_id }}
            display={{ code: 'code', name: 'name' }}
            value={value.partner_id || null}
            onChange={(partner) => onChange({ partner_id: partner ? String(partner.id) : '' })}
            aria-invalid={errors.partner_id ? true : undefined}
            aria-describedby={errors.partner_id ? `${partnerId}-error` : undefined}
          />
        </ReportField>
      )}
    </ReportBar>
  );
}
