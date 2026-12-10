import type { TFunction } from 'i18next';
import { z } from 'zod';
import type { Currency as MoneyCurrency } from '@/components/shared/money-input';
import type { Currency } from '@/features/currencies/api';
import type { Money } from '@/lib/money';
import type { JournalEntry } from './api';

// The fields of S2-06 part 2, as `SaveJournalEntryRequest` checks them: a date, a description up to 500, a
// reference up to 50 (empty sent as null), the branch an id or none. The lines are the server's to check
// (V-04, V-10, V-13, V-14, decision 118): each answers on `lines.n.field`. Part 1 has no currency or rate
// column (PK-05-P4-03): a line keeps the currency it was saved with, and a newly picked account gives its
// own currency, else the base one (part 2); the rate is kept while the currency is, and left to the server
// (1 for the base) when it changes.

/** The picked account: a row of `GET /api/v1/accounts` carries `currency`, a saved line's account does not. */
export type LineAccount = { id: number; code: string; name_ar: string; currency?: { id: number; code: string } | null };

export type FormLine = {
  account_id: number | null;
  account: LineAccount | null;
  cost_center_id: number | null;
  description: string;
  /** The currency the line was saved with; null on a new line. */
  currency: { id: number; code: string; decimal_places: number } | null;
  exchange_rate: string | null;
  debit: Money;
  credit: Money;
};

export type EntryForm = { entry_date: string; branch_id: string; reference: string; description: string; lines: FormLine[] };

export type PayloadLine = {
  account_id: number | null;
  cost_center_id: number | null;
  description: string | null;
  currency_id: number | null;
  exchange_rate: string | null;
  debit: Money | null;
  credit: Money | null;
};

/** The body of `POST`, `PUT` and `…/preview`: `line_no` follows the order of `lines`. */
export type EntryPayload = { entry_date: string; branch_id: number | null; reference: string | null; description: string; lines: PayloadLine[] };

/** The branch select's value for «بلا فرع»: a select item cannot hold an empty value. */
export const NO_BRANCH = 'none';

export const emptyLine = (): FormLine => ({ account_id: null, account: null, cost_center_id: null, description: '', currency: null, exchange_rate: null, debit: '', credit: '' });

/** The line's currency: a newly picked account's own, else the base; otherwise the one it was saved with. */
export function lineCurrency(line: FormLine, currencies: Currency[]): MoneyCurrency & { id: number } {
  const base = currencies.find((currency) => currency.is_base) ?? { id: 0, code: '', decimal_places: 2 };
  if (line.account && 'currency' in line.account) {
    const own = line.account.currency;
    if (!own) return base;
    // A currency switched off since is still the account's: its id is sent, with the base's places shown.
    return currencies.find((currency) => currency.id === own.id) ?? { ...own, decimal_places: base.decimal_places };
  }
  return line.currency ?? base;
}

export function toForm(entry: JournalEntry): EntryForm {
  return {
    entry_date: entry.entry_date,
    branch_id: entry.branch ? String(entry.branch.id) : NO_BRANCH,
    reference: entry.reference ?? '',
    description: entry.description,
    lines: entry.lines.map((line) => ({
      account_id: line.account.id,
      account: { id: line.account.id, code: line.account.code, name_ar: line.account.name_ar },
      cost_center_id: line.cost_center?.id ?? null,
      description: line.description ?? '',
      currency: line.currency,
      exchange_rate: line.exchange_rate,
      debit: line.debit ?? '',
      credit: line.credit ?? '',
    })),
  };
}

export function toPayload(values: EntryForm, currencies: Currency[]): EntryPayload {
  return {
    entry_date: values.entry_date,
    branch_id: values.branch_id === NO_BRANCH ? null : Number(values.branch_id),
    reference: values.reference.trim() || null,
    description: values.description.trim(),
    lines: values.lines.map((line) => {
      const currency = lineCurrency(line, currencies);
      return {
        account_id: line.account_id,
        cost_center_id: line.cost_center_id,
        description: line.description.trim() || null,
        currency_id: currency.id || null,
        exchange_rate: currency.id === line.currency?.id ? line.exchange_rate : null,
        debit: line.debit || null,
        credit: line.credit || null,
      };
    }),
  };
}

/** The header's checks before a save; the server's answer is the rest. */
export function entrySchema(t: TFunction) {
  const m = (key: string) => t(`journal.form.${key}`);
  return z.object({
    entry_date: z.string().min(1, m('dateRequired')),
    branch_id: z.string(),
    reference: z.string().trim().max(50, m('referenceLong')),
    description: z.string().trim().min(1, m('descriptionRequired')).max(500, m('descriptionLong')),
    lines: z.array(z.custom<FormLine>()),
  });
}
