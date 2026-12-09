import { zodResolver } from '@hookform/resolvers/zod';
import { Controller, useForm } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { DateInput } from '@/components/shared/date-input';
import { FormDialog } from '@/components/shared/form-dialog';
import { FormField } from '@/components/shared/form-field';
import { toast } from '@/components/shared/toast';
import * as Input from '@/components/ui/input';
import { lastDays } from '@/lib/date';
import { useMe } from '@/lib/permissions';
import { FailureAlert } from '@/features/auth/failure';
import { useSaveRate, type Currency, type Rate } from './api';
import { rateSchema, type RateForm, type RateValues } from './schema';

// The dialog form of a rate (S2-03): "سعر جديد" opens on today, in the company's time zone, and on the
// currency's latest rate; "تعديل سعر" on the rate's own date and value. The rate is typed and sent as a
// string, read left to right, under the help line of conventions C2 (one unit of this currency is this
// many of the base currency). `rate_invalid` and `rate_date_taken` show beside their fields; the dialog
// keeps what was typed. It closes as the currency dialog does (FormDialog), asking first when a field changed.

type Field = keyof RateForm;
const FIELDS: Field[] = ['rate_date', 'rate'];
const FORM_ID = 'rate-form';

export function RateDialog({ currency, rate, onClose, returnFocus }: { currency: Currency; rate: Rate | undefined; onClose: () => void; returnFocus: () => HTMLElement | null }) {
  const { t } = useTranslation();
  const me = useMe();
  const save = useSaveRate(currency.id, rate?.id);
  const company = me.data?.company;
  const form = useForm<RateForm, unknown, RateValues>({
    resolver: zodResolver(rateSchema(t)),
    defaultValues: {
      rate_date: rate?.rate_date ?? (company ? lastDays(1, company.timezone).to : ''),
      rate: rate?.rate ?? currency.latest_rate ?? '',
    },
  });

  return (
    <FormDialog
      title={t(rate ? 'currencies.rate.editTitle' : 'currencies.rate.newTitle')}
      id={FORM_ID}
      form={form}
      fields={FIELDS}
      save={save}
      onSaved={() => toast.show({ message: t(rate ? 'currencies.rate.saved' : 'currencies.rate.added') })}
      onClose={onClose}
      returnFocus={returnFocus}
      failure={FailureAlert}
    >
      <FormField name='rate_date' label={t('currencies.rate.date')} required>
        {({ required, ...props }) => (
          <Controller
            control={form.control}
            name='rate_date'
            render={({ field: { ref, value, onChange, onBlur } }) => <DateInput {...props} ref={ref} value={value} onChange={onChange} onBlur={onBlur} aria-required={required} />}
          />
        )}
      </FormField>
      <FormField
        name='rate'
        label={t('currencies.rate.rate')}
        required
        hint={t('currencies.rate.help', { code: currency.code, base: company?.base_currency_code ?? '' })}
      >
        {(props) => (
          <Input.Root hasError={props['aria-invalid']}>
            <Input.Wrapper>
              <Input.Input {...props} {...form.register('rate')} type='text' dir='ltr' inputMode='decimal' autoComplete='off' />
            </Input.Wrapper>
          </Input.Root>
        )}
      </FormField>
    </FormDialog>
  );
}
