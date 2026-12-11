import { zodResolver } from '@hookform/resolvers/zod';
import { useEffect, useState } from 'react';
import { Controller, useForm, type UseFormReturn } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { EntityPicker } from '@/components/shared/entity-picker';
import { FormDialog } from '@/components/shared/form-dialog';
import { FormField } from '@/components/shared/form-field';
import { toast } from '@/components/shared/toast';
import * as Input from '@/components/ui/input';
import { FailureAlert } from '@/features/auth/failure';
import { useSaveTax, useSystemAccount, type AccountRef, type Tax } from './api';
import { taxSchema, type TaxForm, type TaxValues } from './schema';

// The dialog form of S3-03 on the shared FormDialog: "ضريبة جديدة" or "تعديل ضريبة", the five fields of
// part 2 in one column. A new tax opens on the system accounts `vat_output` and `vat_input`; each
// picker lists the final, active accounts of its type (V-18). Changing the rate of a used tax says
// that approved invoices keep theirs. A refused field shows beside it (`tax_rate_invalid`,
// `tax_account_invalid`, the code taken), any other refusal at the top; Escape and "إلغاء" ask first
// when a field changed (decision 93). Enter saves from any field, a closed picker's too; an open one picks.

const FIELDS = ['code', 'name', 'rate', 'sales_account_id', 'purchase_account_id'] as const;
const FORM_ID = 'tax-form';

export function TaxDialog({ tax, onClose }: { tax: Tax | undefined; onClose: () => void }) {
  const { t } = useTranslation();
  const save = useSaveTax(tax?.id);
  const form = useForm<TaxForm, unknown, TaxValues>({
    resolver: zodResolver(taxSchema(t)),
    defaultValues: {
      code: tax?.code ?? '',
      name: tax?.name ?? '',
      rate: tax?.rate ?? '',
      sales_account_id: String(tax?.sales_account?.id ?? ''),
      purchase_account_id: String(tax?.purchase_account?.id ?? ''),
    },
  });
  // The rate's line shows once the rate of a tax an invoice line names is changed (part 1, item 4).
  const rateChanged = form.formState.dirtyFields.rate === true;

  const text = (name: 'code' | 'name' | 'rate', hint?: string) => (
    <FormField name={name} label={t(`taxes.form.${name}`)} hint={hint} required>
      {(props) => (
        <Input.Root hasError={props['aria-invalid']} className={name === 'rate' ? 'max-w-40' : undefined}>
          <Input.Wrapper>
            <Input.Input {...props} {...form.register(name)} dir={name === 'name' ? undefined : 'ltr'} inputMode={name === 'rate' ? 'decimal' : undefined} autoComplete='off' />
          </Input.Wrapper>
        </Input.Root>
      )}
    </FormField>
  );

  return (
    <FormDialog
      title={t(tax ? 'taxes.form.editTitle' : 'taxes.form.newTitle')}
      id={FORM_ID}
      form={form}
      fields={FIELDS}
      save={save}
      onSaved={() => toast.show({ message: t(tax ? 'taxes.form.saved' : 'taxes.form.added') })}
      onClose={onClose}
      // Opened from the row menu, the opener (the menu item) is gone: the row takes the focus instead.
      returnFocus={() => (tax ? document.querySelector<HTMLElement>(`table[aria-label="${t('taxes.list.caption')}"] tr[data-row-id="${tax.id}"]`) : null)}
      failure={FailureAlert}
    >
      {text('code')}
      {text('name')}
      {text('rate', tax?.in_use && rateChanged ? t('taxes.form.usedRate') : t('taxes.form.rateHint'))}
      <AccountPicker form={form} name='sales_account_id' type='liability' systemKey='vat_output' own={tax?.sales_account ?? null} />
      <AccountPicker form={form} name='purchase_account_id' type='asset' systemKey='vat_input' own={tax?.purchase_account ?? null} />
    </FormDialog>
  );
}

/** A tax account picker; a new tax opens on its system account, an edit on the tax's own account. */
function AccountPicker({
  form,
  name,
  type,
  systemKey,
  own,
}: {
  form: UseFormReturn<TaxForm, unknown, TaxValues>;
  name: 'sales_account_id' | 'purchase_account_id';
  type: 'liability' | 'asset';
  systemKey: 'vat_output' | 'vat_input';
  own: AccountRef | null;
}) {
  const { t } = useTranslation();
  // The account picked in this dialog; until one is, the tax's own or the system account.
  const [picked, setPicked] = useState<AccountRef | null | undefined>(undefined);
  const system = useSystemAccount(type, systemKey, own === null);
  const found = system.data ?? null;
  // The default becomes the field's starting value, so it neither counts as a change nor is lost.
  useEffect(() => {
    if (found && form.getValues(name) === '') form.resetField(name, { defaultValue: String(found.id) });
  }, [found, form, name]);

  return (
    <FormField name={name} label={t(`taxes.form.${name}`)} required>
      {(props) => (
        <Controller
          name={name}
          control={form.control}
          render={({ field }) => (
            // The picker has no ref of its own: the form focuses its box through this one.
            <div ref={(element) => field.ref({ focus: () => element?.querySelector('input')?.focus() })}>
              <EntityPicker<AccountRef>
                {...props}
                endpoint='/api/v1/accounts'
                params={{ 'filter[type]': type, 'filter[postable]': '1' }}
                value={field.value || null}
                selected={picked === undefined ? (own ?? found) : picked}
                display={{ code: 'code', name: 'name_ar' }}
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
