import type { TFunction } from 'i18next';
import { z } from 'zod';
import { westernDigits } from '@/lib/digits';

// The fields of S3-02 part 2, as `SavePartnerRequest` checks them: the code up to 20, the name up to
// 150, the phone up to 30, the email up to 191, the address up to 500, the tax number up to 30, the
// notes up to 2000 (each empty is sent as null), the payment terms a whole number 0 to 365. The code being
// free and one kind at least (V-17), the accounts' type and the amount's form (R-09) are the server's
// checks, said beside their fields. The fields of a kind that is off are sent as null: the receivable
// account and the credit limit without the customer kind, the payable account without the supplier
// kind, the payment terms without either; an empty account is the server's default control account.

/** The currency select's value for "عملة الأساس": a select item cannot hold an empty value. */
export const BASE_CURRENCY = 'base';

const text = (max: number, message: string) =>
  z
    .string()
    .trim()
    .max(max, message)
    .transform((value) => value || null);

export function partnerSchema(t: TFunction) {
  const m = (key: string) => t(`partners.form.${key}`);
  return z
    .object({
      code: z.string().trim().min(1, m('codeRequired')).max(20, m('tooLong')),
      name: z.string().trim().min(1, m('nameRequired')).max(150, m('tooLong')),
      is_customer: z.boolean(),
      is_supplier: z.boolean(),
      tax_number: text(30, m('tooLong')),
      phone: text(30, m('tooLong')),
      email: text(191, m('tooLong')),
      address: text(500, m('tooLong')),
      currency_id: z.string(),
      receivable_account_id: z.string(),
      payable_account_id: z.string(),
      credit_limit: z.string(),
      // Arabic-Indic digits are read as 0–9, as every number field of the app.
      payment_terms_days: z.string().trim().transform(westernDigits),
      notes: text(2000, m('tooLong')),
    })
    .superRefine((values, context) => {
      // The terms are checked only while a kind is on: hidden, they are sent as null and never block the save.
      const days = values.payment_terms_days;
      if ((values.is_customer || values.is_supplier) && !(/^\d{0,3}$/.test(days) && (days === '' || Number(days) <= 365))) context.addIssue({ code: 'custom', path: ['payment_terms_days'], message: m('termsRange') });
    })
    .transform(({ currency_id, receivable_account_id, payable_account_id, credit_limit, payment_terms_days, ...values }) => ({
      ...values,
      currency_id: currency_id === BASE_CURRENCY ? null : Number(currency_id),
      receivable_account_id: values.is_customer && receivable_account_id ? Number(receivable_account_id) : null,
      payable_account_id: values.is_supplier && payable_account_id ? Number(payable_account_id) : null,
      credit_limit: values.is_customer && credit_limit ? credit_limit : null,
      payment_terms_days: (values.is_customer || values.is_supplier) && payment_terms_days ? Number(payment_terms_days) : null,
    }));
}

export type PartnerForm = z.input<ReturnType<typeof partnerSchema>>;
export type PartnerValues = z.output<ReturnType<typeof partnerSchema>>;
