import { useFormContext, useWatch } from 'react-hook-form';
import { LinesEditor, type LineColumn } from '@/components/shared/lines-editor';
import type { Currency } from '@/features/currencies/api';
import type { Invoice } from './api';
import { formCurrency, newLine, type FormLine, type InvoiceForm } from './schema';

// The lines of S3-06, part 1: description, revenue account (final, active, no system account, open to the
// invoice's currency), quantity and unit price. The cost center, discount, tax and the preview's amounts
// come with PK-07-P4-03. Nothing is calculated here.

export function InvoiceLines({ currencies, own, errors }: { currencies: Currency[]; own: Invoice['currency'] | undefined; errors: Record<string, string[]> | undefined }) {
  const { getValues, control } = useFormContext<InvoiceForm>();
  const currencyId = useWatch({ control, name: 'currency_id' });
  const currency = formCurrency(currencyId, currencies, own) ?? { code: '', decimal_places: 2 };

  const columns: LineColumn<FormLine>[] = [
    { key: 'description', header: 'invoices.form.description', width: 'fill', control: { type: 'text' } },
    {
      key: 'account_id',
      header: 'invoices.form.account',
      width: 'lg',
      control: {
        type: 'picker',
        endpoint: '/api/v1/accounts',
        params: { 'filter[type]': 'revenue', 'filter[postable]': '1', 'filter[exclude_system]': '1', 'filter[usable_currency_id]': currencyId },
        display: { code: 'code', name: 'name_ar' },
        entity: 'account',
      },
    },
    { key: 'quantity', header: 'invoices.form.quantity', width: 'sm', control: { type: 'decimal' } },
    { key: 'unit_price', header: 'invoices.form.unitPrice', width: 'md', control: { type: 'money', currency: () => currency } },
  ];

  return <LinesEditor<FormLine> name='items' caption='invoices.form.lines' columns={columns} newLine={() => newLine(getValues('items').at(-1))} minLines={1} errors={errors} />;
}
