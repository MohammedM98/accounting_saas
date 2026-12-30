import { useQuery } from '@tanstack/react-query';
import { useEffect, useRef } from 'react';
import { Controller, useFormContext, useWatch } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { DateInput } from '@/components/shared/date-input';
import { EntityPicker, useEntity } from '@/components/shared/entity-picker';
import { FormField } from '@/components/shared/form-field';
import { DecimalInput, fit } from '@/components/shared/money-input';
import * as Select from '@/components/ui/select';
import * as Switch from '@/components/ui/switch';
import type { Branch } from '@/features/branches/api';
import { BranchField } from '@/features/branches/BranchField';
import { latestRate, type Currency } from '@/features/currencies/api';
import { useCan } from '@/lib/permissions';
import type { Invoice } from './api';
import { formCurrency, type InvoiceForm, type InvoicePartner } from './schema';

// The header of S3-06 (part 1, item 3), in a grid from start to end: customer, with the tax number and the
// address under it, invoice date, due date, branch; then currency, rate (only when the currency is not the
// base), "الأسعار شاملة الضريبة". A customer brings its currency (part 2): its own one; with none, the base in
// place of what the customer before brought, and a currency chosen by hand stays. A currency brings the
// latest rate on or before the invoice date; a rate typed by hand stays when the date changes.

/** A customer as `GET /api/v1/partners/{id}` answers it: what the header reads of it. */
type Customer = InvoicePartner & { tax_number: string | null; address: string | null; currency: { id: number; code: string } | null };

const PARTNERS = '/api/v1/partners';

export type InvoiceHeaderProps = {
  branches: Branch[];
  currencies: Currency[];
  /** The saved draft, whose branch and currency are offered even when switched off since. */
  invoice: Invoice | undefined;
  /** The customer whose currency the form already holds: a saved draft's, or a kept form's. */
  settled: number | null;
  /** "عميل جديد": keeps the form and opens S3-02. */
  onNewCustomer: () => void;
};

export function InvoiceHeader({ branches, currencies, invoice, settled, onNewCustomer }: InvoiceHeaderProps) {
  const { t } = useTranslation();
  const can = useCan();
  const { control, setValue, getValues, formState } = useFormContext<InvoiceForm>();
  const [partnerId, partner, currencyId, date] = useWatch({ control, name: ['partner_id', 'partner', 'currency_id', 'invoice_date'] });
  const label = (name: string) => t(`invoices.form.${name}`);

  const saved = invoice?.partner.id === partnerId ? invoice?.partner : undefined;
  const record = useEntity<Customer>(PARTNERS, partnerId === null || saved ? null : String(partnerId)).data?.data;
  const facts = saved ?? record;

  const base = currencies.find((currency) => currency.is_base);
  const currency = formCurrency(currencyId, currencies, invoice?.currency);
  const foreign = currency !== undefined && !currency.is_base;
  const latest = useQuery({ ...latestRate(currencyId, date), enabled: foreign && date !== '' });
  const proposed = latest.data && fit(latest.data.data?.rate ?? '', 2);
  // The rate this form proposed: the one a new date replaces.
  const filled = useRef<string | null>(null);

  // What the form fills by itself marks an untouched form as changed no more than its defaults do.
  const dirty = { shouldDirty: formState.isDirty };
  const changeCurrency = (id: string, options: { shouldDirty: boolean }) => {
    if (id === getValues('currency_id')) return;
    filled.current = null;
    setValue('exchange_rate', '', options);
    setValue('currency_id', id, options);
  };

  // A customer chosen, from the list, the address or S3-02, brings its currency once.
  const applied = useRef<{ partner: number | null; currency: string | null }>({ partner: settled, currency: null });
  useEffect(() => {
    if (!record || record.id === applied.current.partner) return;
    const own = currencies.find((c) => c.id === record.currency?.id);
    if (own) changeCurrency(String(own.id), dirty);
    else if (base && applied.current.currency === getValues('currency_id')) changeCurrency(String(base.id), dirty);
    applied.current = { partner: record.id, currency: own ? String(own.id) : null };
  });

  useEffect(() => {
    if (proposed === undefined) return;
    const now = getValues('exchange_rate');
    if (now === '' || now === filled.current) {
      if (now !== proposed) setValue('exchange_rate', proposed, { shouldDirty: formState.isDirty, shouldValidate: formState.isSubmitted });
      filled.current = proposed;
    } else if (now === proposed) filled.current = proposed;
    // Only a new proposal (another date or currency) may replace the rate, never the user's own typing.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [proposed, currencyId, date]);

  return (
    <>
      <FormField
        name='partner_id'
        label={label('customer')}
        required
        hint={
          facts && (facts.tax_number || facts.address) ? (
            <span className='flex min-w-0 flex-col'>
              {facts.tax_number && (
                <span>
                  {label('taxNumber')}
                  <bdi dir='ltr'>
                    {facts.tax_number}
                  </bdi>
                </span>
              )}
              {facts.address && (
                <span>
                  {label('address')}
                  <bdi>{facts.address}</bdi>
                </span>
              )}
            </span>
          ) : undefined
        }
      >
        {(props) => (
          <Controller
            name='partner_id'
            control={control}
            render={({ field }) => (
              <EntityPicker<InvoicePartner>
                {...props}
                endpoint={PARTNERS}
                params={{ 'filter[kind]': 'customer', 'filter[is_active]': '1' }}
                display={{ code: 'code', name: 'name' }}
                value={field.value}
                selected={partner}
                onChange={(customer) => {
                  setValue('partner', customer && { id: customer.id, code: customer.code, name: customer.name }, { shouldDirty: true });
                  field.onChange(customer?.id ?? null);
                }}
                createAction={can('partners.manage') ? { label: label('newCustomer'), to: onNewCustomer } : undefined}
              />
            )}
          />
        )}
      </FormField>
      <FormField name='invoice_date' label={label('date')} required>
        {(props) => <Controller name='invoice_date' control={control} render={({ field }) => <DateInput {...props} ref={field.ref} value={field.value} onChange={field.onChange} onBlur={field.onBlur} />} />}
      </FormField>
      <FormField name='due_date' label={label('dueDate')}>
        {(props) => <Controller name='due_date' control={control} render={({ field }) => <DateInput {...props} keepTyped ref={field.ref} value={field.value} onChange={field.onChange} onBlur={field.onBlur} />} />}
      </FormField>
      <BranchField branches={branches} own={invoice?.branch ?? null} />
      <FormField name='currency_id' label={label('currency')} required>
        {({ id, 'aria-describedby': describedBy, 'aria-invalid': invalid }) => (
          <Controller
            name='currency_id'
            control={control}
            render={({ field }) => (
              <Select.Root value={field.value} onValueChange={(next) => next && changeCurrency(next, { shouldDirty: true })} hasError={invalid}>
                <Select.Trigger ref={field.ref} id={id} dir='ltr' aria-describedby={describedBy} aria-invalid={invalid} onBlur={field.onBlur}>
                  <Select.Value />
                </Select.Trigger>
                <Select.Content>
                  {[...currencies, ...(invoice && !currencies.some((c) => c.id === invoice.currency.id) ? [invoice.currency] : [])].map((option) => (
                    <Select.Item key={option.id} value={String(option.id)}>
                      {option.code}
                    </Select.Item>
                  ))}
                </Select.Content>
              </Select.Root>
            )}
          />
        )}
      </FormField>
      {foreign && (
        <FormField name='exchange_rate' label={label('rate')} required hint={proposed === '' ? label('noRate') : undefined}>
          {(props) => <Controller name='exchange_rate' control={control} render={({ field }) => <DecimalInput {...props} places={8} value={field.value} onChange={field.onChange} onBlur={field.onBlur} />} />}
        </FormField>
      )}
      <FormField name='prices_include_tax' label={label('pricesIncludeTax')}>
        {(props) => (
          <Controller
            name='prices_include_tax'
            control={control}
            render={({ field }) => <Switch.Root {...props} ref={field.ref} checked={field.value} onCheckedChange={field.onChange} onBlur={field.onBlur} />}
          />
        )}
      </FormField>
    </>
  );
}
