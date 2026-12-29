import type { TFunction } from 'i18next';
import { z } from 'zod';
import type { Currency as MoneyCurrency } from '@/components/shared/money-input';
import type { Currency } from '@/features/currencies/api';
import type { Money } from '@/lib/money';
import type { JournalEntry } from './api';

// The fields of S2-06 part 2, as `SaveJournalEntryRequest` checks them: a date, a description up to 500, a
// reference up to 50 (empty sent as null), the branch an id or none. The lines are the server's to check
// (V-04, V-10, V-13, V-14, decision 118): each answers on `lines.n.field`. A line's currency is its
// `currency_id` select; picking an account sets it to the account's currency, else the base (part 2), and
// `Lines.tsx` sets the rate from the latest one when the currency changes. A line sends the rate it holds.

/** The picked account: a row of `GET /api/v1/accounts` carries `currency`, a saved line's account does not. */
export type LineAccount = { id: number; code: string; name_ar: string; is_control: boolean; currency?: { id: number; code: string } | null };

export type LineCurrency = { id: number; code: string; decimal_places: number };

export type FormLine = {
  account_id: number | null;
  account: LineAccount | null;
  /** The party of a line on a control account (V-15); empty on any other. */
  partner_id: number | null;
  partner: { id: number; code: string; name: string } | null;
  cost_center_id: number | null;
  cost_center: { id: number; code: string; name: string } | null;
  description: string;
  /** The select's value: the currency's id as a string. */
  currency_id: string;
  /** The line's currency when it is not an active one (saved before it was switched off, or an account's own). */
  currency: LineCurrency | null;
  exchange_rate: string | null;
  debit: Money;
  credit: Money;
};

export type EntryForm = { entry_date: string; branch_id: string; reference: string; description: string; lines: FormLine[] };

export type PayloadLine = {
  account_id: number | null;
  partner_id: number | null;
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

/** A new line, in the base currency. */
export const emptyLine = (base: Currency | undefined): FormLine => ({
  account_id: null,
  account: null,
  partner_id: null,
  partner: null,
  cost_center_id: null,
  cost_center: null,
  description: '',
  currency_id: base ? String(base.id) : '',
  currency: null,
  exchange_rate: null,
  debit: '',
  credit: '',
});

/** The line shows its partner: its account is a control account (part 1.4). */
export const takesPartner = (line: FormLine | undefined) => line?.account?.is_control === true;

/** The line's currency: the active one chosen, else the one it keeps (switched off since), else the base. */
export function lineCurrency(line: FormLine, currencies: Currency[]): MoneyCurrency & { id: number } {
  const chosen = currencies.find((currency) => String(currency.id) === line.currency_id);
  if (chosen) return chosen;
  if (line.currency && String(line.currency.id) === line.currency_id) return line.currency;
  return currencies.find((currency) => currency.is_base) ?? { id: 0, code: '', decimal_places: 2 };
}

export function toForm(entry: JournalEntry): EntryForm {
  return {
    entry_date: entry.entry_date,
    branch_id: entry.branch ? String(entry.branch.id) : NO_BRANCH,
    reference: entry.reference ?? '',
    description: entry.description,
    lines: entry.lines.map((line) => ({
      account_id: line.account.id,
      account: { id: line.account.id, code: line.account.code, name_ar: line.account.name_ar, is_control: line.account.is_control },
      partner_id: line.partner?.id ?? null,
      partner: line.partner,
      cost_center_id: line.cost_center?.id ?? null,
      cost_center: line.cost_center,
      description: line.description ?? '',
      currency_id: String(line.currency.id),
      currency: line.currency,
      exchange_rate: line.exchange_rate,
      debit: side(line.debit),
      credit: side(line.credit),
    })),
  };
}

/** A saved side: the API answers the empty one as 0.0000 (the column's default); the form holds it empty. */
const side = (amount: Money | null) => (amount && /[1-9]/.test(amount) ? amount : '');

export function toPayload(values: EntryForm, currencies: Currency[]): EntryPayload {
  return {
    entry_date: values.entry_date,
    branch_id: values.branch_id === NO_BRANCH ? null : Number(values.branch_id),
    reference: values.reference.trim() || null,
    description: values.description.trim(),
    lines: values.lines.map((line) => ({
      account_id: line.account_id,
      // Only what the line shows: an account that is no control account takes no partner (V-15).
      partner_id: takesPartner(line) ? line.partner_id : null,
      cost_center_id: line.cost_center_id,
      description: line.description.trim() || null,
      ...sides(line, currencies),
    })),
  };
}

/** What `POST …/preview` reads of a line (the server leaves out a line it cannot read yet). */
export type PreviewBody = { entry_date: string; lines: Pick<PayloadLine, 'currency_id' | 'exchange_rate' | 'debit' | 'credit'>[] };

/** The preview's body: only the date and the lines' currencies, rates and amounts, so a description typed sends nothing. */
export function toPreview(entryDate: string, lines: FormLine[], currencies: Currency[]): PreviewBody {
  return { entry_date: entryDate, lines: lines.map((line) => sides(line, currencies)) };
}

function sides(line: FormLine, currencies: Currency[]) {
  return {
    currency_id: lineCurrency(line, currencies).id || null,
    exchange_rate: line.exchange_rate?.trim() || null,
    debit: line.debit || null,
    credit: line.credit || null,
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
