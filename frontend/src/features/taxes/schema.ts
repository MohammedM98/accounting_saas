import type { TFunction } from 'i18next';
import { z } from 'zod';
import { westernDigits } from '@/lib/digits';

// The fields of S3-03 part 2, as `SaveTaxRequest` checks them: the code up to 20 and the name up to
// 100, both required; the rate a string of up to three digits and four places (decision 139: never a
// JSON number), Arabic-Indic digits and the Arabic decimal sign read as Western ones; both accounts
// required. Whether the rate is above 100 and the accounts' type are the server's checks (V-18), so
// `tax_rate_invalid` and `tax_account_invalid` show as the server says them.

const account = (message: string) =>
  z
    .string()
    .min(1, message)
    .transform((value) => Number(value));

export function taxSchema(t: TFunction) {
  return z.object({
    code: z.string().trim().min(1, t('taxes.form.codeRequired')).max(20, t('taxes.form.codeLong')),
    name: z.string().trim().min(1, t('taxes.form.nameRequired')).max(100, t('taxes.form.nameLong')),
    rate: z
      .string()
      .transform((value) => westernDigits(value).replace(/[٫,]/g, '.').trim())
      .pipe(z.string().min(1, t('taxes.form.rateRequired')).regex(/^\d{1,3}(\.\d{1,4})?$/, t('taxes.form.rateFormat'))),
    sales_account_id: account(t('taxes.form.accountRequired')),
    purchase_account_id: account(t('taxes.form.accountRequired')),
  });
}

export type TaxForm = z.input<ReturnType<typeof taxSchema>>;
export type TaxValues = z.output<ReturnType<typeof taxSchema>>;
