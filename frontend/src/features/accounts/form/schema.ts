import type { TFunction } from 'i18next';
import { z } from 'zod';

// The fields of S2-02 part 2, as `StoreAccountRequest` checks them: the code up to 20, the Arabic name
// up to 150, the English name up to 150 (empty is sent as null), a type and a nature; the parent and
// the currency are ids or none. The code being free (V-01), the parent being a group of the same type
// (V-02) and the currency's type (V-03) are the server's checks, said beside their fields.

export const TYPES = ['asset', 'liability', 'equity', 'revenue', 'expense'] as const;

/** The currency select's value for "أي عملة": a select item cannot hold an empty value. */
export const ANY_CURRENCY = 'any';

/** Only an asset or liability account is limited to a currency (V-03). */
export const takesCurrency = (type: string) => type === 'asset' || type === 'liability';

/** The nature a type starts with (part 2): debit for assets and expenses, credit for the others. */
export const natureOf = (type: string) => (type === 'asset' || type === 'expense' ? 'debit' : 'credit');

const id = (value: string) => (value === '' || value === ANY_CURRENCY ? null : Number(value));

export function accountSchema(t: TFunction) {
  const m = (key: string) => t(`accounts.form.${key}`);
  return z.object({
    parent_id: z.string().transform(id),
    // Empty until a type or a parent is chosen.
    type: z.string().min(1, m('typeRequired')),
    code: z.string().trim().min(1, m('codeRequired')).max(20, m('codeLong')),
    name_ar: z.string().trim().min(1, m('nameRequired')).max(150, m('nameLong')),
    name_en: z
      .string()
      .trim()
      .max(150, m('nameEnLong'))
      .transform((name) => name || null),
    is_group: z.boolean(),
    normal_balance: z.string().min(1, m('natureRequired')),
    currency_id: z.string().transform(id),
  });
}

export type AccountForm = z.input<ReturnType<typeof accountSchema>>;
export type AccountValues = z.output<ReturnType<typeof accountSchema>>;
