import type { TFunction } from 'i18next';
import { z } from 'zod';
import { westernDigits } from '@/lib/digits';

// The fields of S3-04 part 2, as `SaveCashAccountRequest` checks them: the name up to 150, the bank's
// name and branch up to 100, the account number up to 50, the IBAN letters and digits up to 34, typed or
// pasted in groups with spaces; the invisible direction marks that Arabic pages put around numbers are
// dropped. The four bank fields are checked for a bank only, and sent as null for a
// cash box, so what a hidden field holds never blocks the save. Whether the ledger account fits the
// currency and is free is the server's check (V-19: `cash_ledger_invalid`, `cash_ledger_taken`).

/** The branch select's value for none: a select item cannot hold an empty value. */
export const NO_BRANCH = 'none';

const text = z
  .string()
  .trim()
  .transform((value) => value || null);
const digits = z.string().transform((value) => westernDigits(value).replace(/\p{Cf}/gu, '').trim() || null);
const iban = z.string().transform((value) => westernDigits(value).replace(/[\s\p{Cf}]/gu, '') || null);

const BANK_LIMITS = { bank_name: 100, bank_branch: 100, account_number: 50, iban: 34 } as const;

export function cashAccountSchema(t: TFunction) {
  const m = (key: string) => t(`cashAccounts.form.${key}`);
  const id = (message: string) => z.string().min(1, message).transform(Number);
  return z
    .object({
      type: z.enum(['cash', 'bank']),
      name: z.string().trim().min(1, m('nameRequired')).max(150, m('tooLong')),
      branch_id: z.string().transform((value) => (value === NO_BRANCH ? null : Number(value))),
      currency_id: id(m('currencyRequired')),
      account_id: id(m('accountRequired')),
      bank_name: text,
      bank_branch: text,
      account_number: digits,
      iban,
    })
    .superRefine((values, context) => {
      if (values.type !== 'bank') return;
      for (const [name, max] of Object.entries(BANK_LIMITS)) {
        if ((values[name as keyof typeof BANK_LIMITS]?.length ?? 0) > max) context.addIssue({ code: 'custom', path: [name], message: m('tooLong') });
      }
      if (values.iban && !/^[A-Za-z0-9]+$/.test(values.iban)) context.addIssue({ code: 'custom', path: ['iban'], message: m('ibanFormat') });
    })
    .transform((values) => (values.type === 'bank' ? values : { ...values, bank_name: null, bank_branch: null, account_number: null, iban: null }));
}

export type CashAccountForm = z.input<ReturnType<typeof cashAccountSchema>>;
export type CashAccountValues = z.output<ReturnType<typeof cashAccountSchema>>;
