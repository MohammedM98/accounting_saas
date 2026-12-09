import { zodResolver } from '@hookform/resolvers/zod';
import { useForm, type Resolver } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { FormDialog } from '@/components/shared/form-dialog';
import { FormField } from '@/components/shared/form-field';
import { toast } from '@/components/shared/toast';
import * as Input from '@/components/ui/input';
import { FailureAlert } from '@/features/auth/failure';
import { useSaveCurrency, type Currency } from './api';
import { currencyNamesSchema, currencySchema, type CurrencyForm, type CurrencyNames, type CurrencyValues } from './schema';

// The dialog form of S2-03 (ui-prompts 1.3): "عملة جديدة" or "تعديل عملة", the five fields in one
// column, "حفظ" first and "إلغاء". The code and the places are set at creation only (screens S2,
// point 5): an edit shows them locked and sends the three names. A refused field shows beside it
// (the code taken), any other refusal at the top of the dialog, which stays open with what was typed;
// it closes as FormDialog does, asking first when a field changed.

type Field = keyof CurrencyForm;
const FIELDS: Field[] = ['code', 'name_ar', 'name_en', 'symbol', 'decimal_places'];
const FORM_ID = 'currency-form';

export function CurrencyDialog({ currency, onClose, returnFocus }: { currency: Currency | undefined; onClose: () => void; returnFocus: () => HTMLElement | null }) {
  const { t } = useTranslation();
  const save = useSaveCurrency(currency?.id);
  const resolver = zodResolver(currency ? currencyNamesSchema(t) : currencySchema(t)) as unknown as Resolver<CurrencyForm, unknown, CurrencyValues | CurrencyNames>;
  const form = useForm<CurrencyForm, unknown, CurrencyValues | CurrencyNames>({
    resolver,
    defaultValues: {
      code: currency?.code ?? '',
      name_ar: currency?.name_ar ?? '',
      name_en: currency?.name_en ?? '',
      symbol: currency?.symbol ?? '',
      decimal_places: String(currency?.decimal_places ?? 2),
    },
  });

  const input = (name: Field, { ltr = false, required = true, numeric = false, locked }: { ltr?: boolean; required?: boolean; numeric?: boolean; locked?: string } = {}) => (
    <FormField name={name} label={t(`currencies.form.${name}`)} required={required && locked === undefined} hint={locked !== undefined ? t('currencies.form.locked') : undefined} disabled={locked !== undefined}>
      {(props) => (
        <Input.Root hasError={props['aria-invalid']}>
          <Input.Wrapper>
            {locked !== undefined ? (
              // Set at creation and shown, not sent: an edit takes the three names only.
              <Input.Input {...props} value={locked} readOnly disabled dir={ltr ? 'ltr' : undefined} />
            ) : (
              <Input.Input {...props} {...form.register(name)} dir={ltr ? 'ltr' : undefined} autoComplete='off' inputMode={numeric ? 'numeric' : undefined} />
            )}
          </Input.Wrapper>
        </Input.Root>
      )}
    </FormField>
  );

  return (
    <FormDialog
      title={t(currency ? 'currencies.form.editTitle' : 'currencies.form.newTitle')}
      id={FORM_ID}
      form={form}
      fields={FIELDS}
      save={save}
      onSaved={() => toast.show({ message: t(currency ? 'currencies.form.saved' : 'currencies.form.added') })}
      onClose={onClose}
      returnFocus={returnFocus}
      failure={FailureAlert}
    >
      {input('code', { ltr: true, locked: currency?.code })}
      {input('name_ar')}
      {input('name_en', { ltr: true })}
      {input('symbol')}
      {input('decimal_places', { ltr: true, numeric: true, locked: currency && String(currency.decimal_places) })}
    </FormDialog>
  );
}
