import type { TFunction } from 'i18next';
import { z } from 'zod';
import { fit, type Currency as MoneyCurrency } from '@/components/shared/money-input';
import { NO_BRANCH } from '@/features/branches/api';
import type { Currency } from '@/features/currencies/api';
import type { Money } from '@/lib/money';
import type { Invoice } from './api';

// The fields of S3-06 part 2, as `SaveInvoiceRequest` checks them. What must be filled is checked here too,
// in Arabic and on every line at once; what an account, a date, an amount or the customer may be is the
// server's to say, beside its field. Amounts, quantities and the rate stay the strings that were typed or
// sent; `fit` only drops the API's trailing zeros.

export type LineAccount = { id: number; code: string; name_ar: string };
export type InvoicePartner = { id: number; code: string; name: string };

export type FormLine = {
  description: string;
  account_id: number | null;
  account: LineAccount | null;
  quantity: string;
  unit_price: Money;
  /** Kept as saved and sent back, so a save loses nothing: their columns come with PK-07-P4-03. */
  cost_center_id: number | null;
  discount_amount: Money | null;
  tax_id: number | null;
};

export type InvoiceForm = {
  partner_id: number | null;
  partner: InvoicePartner | null;
  invoice_date: string;
  due_date: string;
  branch_id: string;
  /** The select's value: the currency's id as a string. */
  currency_id: string;
  /** Empty for the base currency, which shows none. */
  exchange_rate: string;
  prices_include_tax: boolean;
  notes: string;
  items: FormLine[];
};

/** The body of `POST` and `PUT`: `line_no` follows the order of `items`. */
export type InvoicePayload = {
  partner_id: number | null;
  invoice_date: string;
  due_date: string | null;
  branch_id: number | null;
  currency_id: number;
  exchange_rate: string | null;
  prices_include_tax: boolean;
  notes: string | null;
  items: Omit<FormLine, 'account'>[];
};

/** A new line proposes the description and the account of the line before it (part 2). */
export const newLine = (before?: FormLine): FormLine => ({
  description: before?.description ?? '',
  account_id: before?.account_id ?? null,
  account: before?.account ?? null,
  quantity: '1',
  unit_price: '',
  cost_center_id: null,
  discount_amount: null,
  tax_id: null,
});

/** The invoice's currency: an active one, else the one a draft keeps that was switched off since. */
export const formCurrency = (id: string, currencies: Currency[], own: Invoice['currency'] | undefined): (MoneyCurrency & { id: number; is_base?: boolean }) | undefined =>
  currencies.find((currency) => String(currency.id) === id) ?? (own && String(own.id) === id ? own : undefined);

export function toForm(invoice: Invoice): InvoiceForm {
  return {
    partner_id: invoice.partner.id,
    partner: { id: invoice.partner.id, code: invoice.partner.code, name: invoice.partner.name },
    invoice_date: invoice.invoice_date,
    due_date: invoice.due_date ?? '',
    branch_id: invoice.branch ? String(invoice.branch.id) : NO_BRANCH,
    currency_id: String(invoice.currency.id),
    exchange_rate: fit(invoice.exchange_rate, 2),
    prices_include_tax: invoice.prices_include_tax,
    notes: invoice.notes ?? '',
    items: invoice.items.map((item) => ({
      description: item.description,
      account_id: item.account.id,
      account: item.account,
      quantity: fit(item.quantity, 0),
      unit_price: fit(item.unit_price, invoice.currency.decimal_places),
      cost_center_id: item.cost_center?.id ?? null,
      discount_amount: item.discount_amount,
      tax_id: item.tax?.id ?? null,
    })),
  };
}

/** A number left half typed, written whole: ".5" is "0.5", "7." is "7", and a lone point is none. */
const whole = (value: string) => (/^\.|\.$/.test(value) ? fit(value, 0) : value);

export function toPayload(values: InvoiceForm): InvoicePayload {
  return {
    partner_id: values.partner_id,
    invoice_date: values.invoice_date,
    due_date: values.due_date || null,
    branch_id: values.branch_id === NO_BRANCH ? null : Number(values.branch_id),
    currency_id: Number(values.currency_id),
    // The base currency's rate is the server's; one sent for it is not read.
    exchange_rate: whole(values.exchange_rate) || null,
    prices_include_tax: values.prices_include_tax,
    notes: values.notes.trim() || null,
    items: values.items.map((line) => ({
      description: line.description.trim(),
      account_id: line.account_id,
      cost_center_id: line.cost_center_id,
      quantity: whole(line.quantity),
      unit_price: whole(line.unit_price),
      discount_amount: line.discount_amount,
      tax_id: line.tax_id,
    })),
  };
}

const AMOUNTS = ['exchange_rate', 'quantity', 'unit_price', 'discount_amount'];

// The marks the server drops at a text's ends beside the spaces: they show nothing (a direction mark of a pasted text).
const UNSEEN = /^[\s\p{Default_Ignorable_Code_Point}\u2800]+|[\s\p{Default_Ignorable_Code_Point}\u2800]+$/gu;

/** Two bodies of one content: "3" is "3.0000", no discount is a zero one, the base currency's rate is 1, and a text's unseen ends do not count. */
export function samePayload(a: InvoicePayload, b: InvoicePayload): boolean {
  const plain = (body: InvoicePayload) =>
    JSON.stringify(body, (key, value: unknown) => {
      if (AMOUNTS.includes(key)) return fit((value as string | null) ?? (key === 'exchange_rate' ? '1' : '0'), 0);
      return typeof value === 'string' ? value.replace(UNSEEN, '') || null : value;
    });
  return plain(a) === plain(b);
}

const ISO = /^\d{4}-\d{2}-\d{2}$/;

/** What must be filled before a save; the server's answer is the rest. */
export function invoiceSchema(t: TFunction, baseId: number | undefined) {
  const m = (key: string) => t(`invoices.form.${key}`);
  const needed = (value: unknown, message: string, context: z.RefinementCtx, path: (string | number)[]) => {
    if (value === null || value === '') context.addIssue({ code: 'custom', message, path });
  };
  return z.custom<InvoiceForm>().superRefine((values, context) => {
    const long = (value: string, most: number, message: string, path: (string | number)[]) => {
      if (value.trim().length > most) context.addIssue({ code: 'custom', message, path });
    };
    needed(values.partner_id, m('customerRequired'), context, ['partner_id']);
    needed(values.invoice_date, m('dateRequired'), context, ['invoice_date']);
    if (values.due_date && !ISO.test(values.due_date)) context.addIssue({ code: 'custom', message: m('dueDateInvalid'), path: ['due_date'] });
    if (values.currency_id !== String(baseId)) needed(whole(values.exchange_rate), m('rateRequired'), context, ['exchange_rate']);
    long(values.notes, 5000, m('notesLong'), ['notes']);
    values.items.forEach((line, n) => {
      needed(line.description.trim(), m('descriptionRequired'), context, ['items', n, 'description']);
      long(line.description, 255, m('descriptionLong'), ['items', n, 'description']);
      needed(line.account_id, m('accountRequired'), context, ['items', n, 'account_id']);
      needed(whole(line.quantity), m('quantityRequired'), context, ['items', n, 'quantity']);
      needed(whole(line.unit_price), m('priceRequired'), context, ['items', n, 'unit_price']);
    });
  });
}
