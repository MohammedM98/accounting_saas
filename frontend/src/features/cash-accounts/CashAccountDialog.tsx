import { zodResolver } from '@hookform/resolvers/zod';
import { RiExternalLinkLine } from '@remixicon/react';
import { useEffect, useState, type ReactNode } from 'react';
import { Controller, useForm, useWatch } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { useShellDefaults } from '@/app/layout/AppShell';
import { EntityPicker } from '@/components/shared/entity-picker';
import { FormDialog } from '@/components/shared/form-dialog';
import { FormField } from '@/components/shared/form-field';
import { toast } from '@/components/shared/toast';
import * as Input from '@/components/ui/input';
import * as LinkButton from '@/components/ui/link-button';
import * as Select from '@/components/ui/select';
import { FailureAlert } from '@/features/auth/failure';
import { useActiveBranches } from '@/features/branches/api';
import { useActiveCurrencies } from '@/features/currencies/api';
import { useCan } from '@/lib/permissions';
import { useSaveCashAccount, type AccountRef, type CashAccount } from './api';
import { cashAccountSchema, NO_BRANCH, type CashAccountForm, type CashAccountValues } from './schema';

// The dialog form of S3-04 on the shared FormDialog: the type first, the four bank fields for a bank only.
// The ledger picker lists the final, active asset accounts limited to the chosen currency, without the
// cheque and control accounts and the ledgers of other cash accounts (V-19); its own ledger is given as
// `selected`, since the filter leaves it out. Another currency drops the picked ledger,
// and its own currency brings its own ledger back. Once `in_use`, the
// type, the currency and the ledger are closed (decision 142). A refused field shows beside it
// (`cash_ledger_invalid`, `cash_ledger_taken`), any other refusal (`cash_box_negative`) at the top.

const FIELDS = ['type', 'name', 'branch_id', 'currency_id', 'account_id', 'bank_name', 'bank_branch', 'account_number', 'iban'] as const;
const FORM_ID = 'cash-account-form';

export function CashAccountDialog({ box, onClose, returnFocus }: { box: CashAccount | undefined; onClose: () => void; returnFocus: () => HTMLElement | null }) {
  const { t } = useTranslation();
  const can = useCan();
  const shell = useShellDefaults();
  const save = useSaveCashAccount(box?.id);
  const currencies = useActiveCurrencies().data ?? [];
  const branches = useActiveBranches().data ?? [];
  const [ledger, setLedger] = useState<AccountRef | null>(box?.account ?? null);
  const base = currencies.find((currency) => currency.is_base)?.id;
  const form = useForm<CashAccountForm, unknown, CashAccountValues>({
    resolver: zodResolver(cashAccountSchema(t)),
    defaultValues: {
      type: box?.type ?? 'cash',
      name: box?.name ?? '',
      branch_id: String((box ? box.branch?.id : shell.branchId) ?? NO_BRANCH),
      currency_id: String(box?.currency.id ?? base ?? ''),
      account_id: String(box?.account.id ?? ''),
      bank_name: box?.bank_name ?? '',
      bank_branch: box?.bank_branch ?? '',
      account_number: box?.account_number ?? '',
      iban: box?.iban ?? '',
    },
  });
  const [type, currencyId] = useWatch({ control: form.control, name: ['type', 'currency_id'] });
  const locked = box?.in_use === true;

  // The base currency of a new one when the list of currencies answers after the dialog opened: the field's
  // starting value, so it is no change to ask about.
  useEffect(() => {
    if (base !== undefined && form.getValues('currency_id') === '') form.resetField('currency_id', { defaultValue: String(base) });
  }, [base, form]);

  // The active ones, and the cash account's own when it was switched off since (decision 142).
  // The option reads left to right, its code first, inside a box that runs with the other fields.
  const currencyOptions = currencies.map((currency): [string, ReactNode] => [String(currency.id), <bdi dir='ltr'>{`${currency.code} — ${currency.name_ar}`}</bdi>]);
  if (box && !currencies.some((currency) => currency.id === box.currency.id)) currencyOptions.push([String(box.currency.id), box.currency.code]);
  const branchOptions: [string, string][] = [[NO_BRANCH, t('cashAccounts.form.noBranch')], ...branches.map((branch): [string, string] => [String(branch.id), branch.name])];
  if (box?.branch && !branches.some((branch) => branch.id === box.branch!.id)) branchOptions.push([String(box.branch.id), box.branch.name]);
  const code = currencies.find((currency) => String(currency.id) === currencyId)?.code;

  const choice = (name: 'type' | 'branch_id' | 'currency_id', options: [string, ReactNode][], extra: { required?: boolean; hint?: string; closed?: boolean; changed?: (value: string) => void } = {}) => (
    <FormField name={name} label={t(`cashAccounts.form.${name}`)} hint={extra.hint} required={extra.required}>
      {({ id, 'aria-describedby': describedBy, 'aria-invalid': invalid }) => (
        <Controller
          name={name}
          control={form.control}
          render={({ field }) => (
            <Select.Root
              value={field.value}
              onValueChange={(value) => {
                // Radix reports an empty value when the chosen option is not listed yet.
                if (value === '' || value === field.value) return;
                form.clearErrors(name);
                field.onChange(value);
                extra.changed?.(value);
              }}
              disabled={extra.closed || save.isPending}
              hasError={invalid}
            >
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
  );

  const text = (name: 'name' | 'bank_name' | 'bank_branch' | 'account_number' | 'iban', ltr = false) => (
    <FormField name={name} label={t(`cashAccounts.form.${name}`)} required={name === 'name'}>
      {(props) => (
        <Input.Root hasError={props['aria-invalid']}>
          <Input.Wrapper>
            <Input.Input {...props} {...form.register(name)} dir={ltr ? 'ltr' : undefined} autoComplete='off' />
          </Input.Wrapper>
        </Input.Root>
      )}
    </FormField>
  );

  return (
    <FormDialog
      title={t(box ? 'cashAccounts.form.editTitle' : 'cashAccounts.form.newTitle')}
      id={FORM_ID}
      form={form}
      fields={FIELDS}
      save={save}
      onSaved={() => toast.show({ message: t(box ? 'cashAccounts.form.saved' : 'cashAccounts.form.added', { name: form.getValues('name').trim() }) })}
      onClose={onClose}
      returnFocus={returnFocus}
      failure={FailureAlert}
    >
      {choice('type', [['cash', t('status.cash_account.cash')], ['bank', t('status.cash_account.bank')]], {
        required: true,
        closed: locked,
        hint: locked ? t('cashAccounts.form.locked') : undefined,
      })}
      {text('name')}
      {choice('branch_id', branchOptions)}
      {choice('currency_id', currencyOptions, {
        required: true,
        closed: locked,
        changed: (value) => {
          const own = box && String(box.currency.id) === value ? box.account : null;
          setLedger(own);
          form.clearErrors('account_id');
          form.setValue('account_id', String(own?.id ?? ''), { shouldDirty: true });
        },
      })}
      <div className='flex flex-col gap-1.5'>
        <FormField name='account_id' label={t('cashAccounts.form.account_id')} hint={locked || !code ? undefined : t('cashAccounts.form.accountHint', { code })} required>
          {(props) => (
            <Controller
              name='account_id'
              control={form.control}
              render={({ field }) => (
                // The picker has no ref of its own: the form focuses its box through this one.
                <div ref={(element) => field.ref({ focus: () => element?.querySelector('input')?.focus() })}>
                  <EntityPicker<AccountRef>
                    {...props}
                    endpoint='/api/v1/accounts'
                    params={{
                      'filter[type]': 'asset',
                      'filter[postable]': '1',
                      'filter[currency_id]': currencyId,
                      'filter[exclude_reserved]': '1',
                      'filter[exclude_control]': '1',
                      'filter[exclude_cash]': '1',
                    }}
                    value={field.value || null}
                    selected={ledger}
                    disabled={locked || currencyId === ''}
                    display={{ code: 'code', name: 'name_ar' }}
                    onChange={(account) => {
                      form.clearErrors('account_id');
                      setLedger(account);
                      field.onChange(account ? String(account.id) : '');
                    }}
                  />
                </div>
              )}
            />
          )}
        </FormField>
        {!locked && can('accounts.manage') && (
          <LinkButton.Root variant='primary' size='small' underline asChild className='self-start'>
            <Link to='/accounts/new' target='_blank' rel='noopener' aria-label={`${t('cashAccounts.form.createAccount')} ${t('cashAccounts.form.newTab')}`}>
              {t('cashAccounts.form.createAccount')}
              <LinkButton.Icon as={RiExternalLinkLine} aria-hidden />
            </Link>
          </LinkButton.Root>
        )}
      </div>
      {type === 'bank' && (
        <>
          {text('bank_name')}
          {text('bank_branch')}
          {text('account_number', true)}
          {text('iban', true)}
        </>
      )}
    </FormDialog>
  );
}
