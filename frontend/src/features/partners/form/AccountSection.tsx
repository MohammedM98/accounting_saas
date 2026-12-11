import { useState } from 'react';
import { Controller, useFormContext, useWatch } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { EntityPicker } from '@/components/shared/entity-picker';
import { FormField } from '@/components/shared/form-field';
import { FormSection } from '@/components/shared/layout/form-page';
import { MoneyInput } from '@/components/shared/money-input';
import * as Input from '@/components/ui/input';
import * as Select from '@/components/ui/select';
import type { Currency } from '@/features/currencies/api';
import type { PartnerRecord } from './api';
import { BASE_CURRENCY, type PartnerForm } from './schema';

// "الحساب" of S3-02 part 1: the proposed currency; the receivable account and the credit limit while the
// customer kind is on, the payable account while the supplier kind is on, the payment terms while either
// is. Each account picker lists final, active accounts of its type, without the reserved cheque accounts
// and the ledgers of cash boxes and banks (screens S3 point 3); empty, the server sets `receivables` or
// `payables`. A party with booked lines keeps both accounts (V-17), said in the section's line.

type AccountRef = { id: number; code: string; name_ar: string };

const PICKER = {
  'filter[postable]': '1',
  'filter[exclude_reserved]': '1',
  'filter[exclude_cash]': '1',
};

export function AccountSection({ partner, currencies, base, busy }: { partner: PartnerRecord | undefined; currencies: Currency[]; base: { code: string; decimal_places: number }; busy: boolean }) {
  const { t } = useTranslation();
  const form = useFormContext<PartnerForm>();
  const [customer, supplier] = useWatch({
    control: form.control,
    name: ['is_customer', 'is_supplier'],
  });
  // A kind the saved party already has keeps its account once booked lines name the party (V-17); a kind turned on now picks freely.
  const locked = partner?.has_postings === true;

  // The active currencies, and the party's own one when it was switched off since (decision 103).
  const own = partner?.currency;
  const options: [string, string][] = [
    [BASE_CURRENCY, t('partners.form.baseCurrency', { code: base.code })],
    ...currencies.filter((c) => !c.is_base).map((c): [string, string] => [String(c.id), `${c.code} — ${c.name_ar}`]),
    ...(own && !currencies.some((c) => c.id === own.id) ? [[String(own.id), own.code] as [string, string]] : []),
  ];

  return (
    <FormSection title={t('partners.form.accountSection')} line={locked && (partner.is_customer || partner.is_supplier) ? t('partners.form.postingsLocked') : undefined}>
      <FormField name='currency_id' label={t('partners.form.currency_id')} hint={t('partners.form.currencyHint')}>
        {({ id, 'aria-describedby': describedBy, 'aria-invalid': invalid }) => (
          <Controller
            name='currency_id'
            control={form.control}
            render={({ field }) => (
              <Select.Root value={field.value} onValueChange={field.onChange} disabled={busy} hasError={invalid}>
                <Select.Trigger ref={field.ref} id={id} aria-describedby={describedBy} aria-invalid={invalid} onBlur={field.onBlur}>
                  <Select.Value />
                </Select.Trigger>
                <Select.Content>
                  {options.map(([value, text]) => (
                    <Select.Item key={value} value={value}>
                      {text}
                    </Select.Item>
                  ))}
                </Select.Content>
              </Select.Root>
            )}
          />
        )}
      </FormField>
      {customer && <AccountPicker name='receivable_account_id' type='asset' own={partner?.receivable_account ?? null} disabled={(locked && partner.is_customer) || busy} />}
      {supplier && <AccountPicker name='payable_account_id' type='liability' own={partner?.payable_account ?? null} disabled={(locked && partner.is_supplier) || busy} />}
      {customer && (
        <FormField name='credit_limit' label={t('partners.form.credit_limit', { code: base.code })} hint={t('partners.form.creditHint')}>
          {(props) => (
            <Controller
              name='credit_limit'
              control={form.control}
              render={({ field }) => <MoneyInput {...props} ref={field.ref} value={field.value} onChange={field.onChange} onBlur={field.onBlur} currency={base} placeholder={t('partners.form.noLimit')} />}
            />
          )}
        </FormField>
      )}
      {(customer || supplier) && (
        <FormField name='payment_terms_days' label={t('partners.form.payment_terms_days')} hint={t('partners.form.termsHint')}>
          {(props) => (
            <Input.Root hasError={props['aria-invalid']} className='max-w-40'>
              <Input.Wrapper>
                <Input.Input {...props} {...form.register('payment_terms_days')} type='text' inputMode='numeric' dir='ltr' autoComplete='off' />
              </Input.Wrapper>
            </Input.Root>
          )}
        </FormField>
      )}
    </FormSection>
  );
}

/** A control account picker; the box shows the party's own account until another is picked. */
function AccountPicker({ name, type, own, disabled }: { name: 'receivable_account_id' | 'payable_account_id'; type: 'asset' | 'liability'; own: AccountRef | null; disabled: boolean }) {
  const { t } = useTranslation();
  const form = useFormContext<PartnerForm>();
  const [picked, setPicked] = useState<AccountRef | null>(own);
  return (
    <FormField name={name} label={t(`partners.form.${name}`)} hint={t('partners.form.accountHint')}>
      {(props) => (
        <Controller
          name={name}
          control={form.control}
          render={({ field }) => (
            // The picker has no ref of its own: the form focuses its box through this one.
            <div
              ref={(element) =>
                field.ref({
                  focus: () => element?.querySelector('input')?.focus(),
                })
              }
            >
              <EntityPicker<AccountRef>
                {...props}
                endpoint='/api/v1/accounts'
                params={{ 'filter[type]': type, ...PICKER }}
                value={field.value || null}
                selected={picked}
                display={{ code: 'code', name: 'name_ar' }}
                placeholder={t('partners.form.defaultAccount')}
                disabled={disabled}
                onChange={(account) => {
                  form.clearErrors(name);
                  setPicked(account);
                  field.onChange(account ? String(account.id) : '');
                }}
              />
            </div>
          )}
        />
      )}
    </FormField>
  );
}
