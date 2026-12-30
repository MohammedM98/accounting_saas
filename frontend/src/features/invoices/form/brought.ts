import { useQueryClient } from '@tanstack/react-query';
import { useRef, useState } from 'react';
import type { UseFormReturn } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { entityQuery } from '@/components/shared/entity-picker';
import { fit } from '@/components/shared/money-input';
import { latestRate, type Currency } from '@/features/currencies/api';
import type { InvoiceForm, InvoicePartner } from './schema';

// What the form fills in by itself (S3-06 part 2). A customer brings its currency: its own one; with none, the
// base in place of what the customer before brought, and a currency chosen by hand stays. A currency brings
// the latest rate on or before the invoice date; a rate typed by hand stays when the date changes. Each is
// read when the user makes the choice that asks for it, so a save can wait for the answer (`ready`) and a
// saved draft never changes by being open.

export const PARTNERS = '/api/v1/partners';

/** A customer as `GET /api/v1/partners/{id}` answers it: what the header reads of it. */
export type Customer = InvoicePartner & { tax_number: string | null; address: string | null; currency: { id: number; code: string } | null };

export function useBrought(form: UseFormReturn<InvoiceForm>, currencies: Currency[]) {
  const { t } = useTranslation();
  const queryClient = useQueryClient();
  const base = currencies.find((currency) => currency.is_base);
  // The currency and the rate this form filled in: the ones another customer or date may replace.
  const filled = useRef<{ currency: string | null; rate: string | null }>({ currency: null, rate: null });
  // Counts the currencies chosen by hand: a customer's answer that comes after one leaves it.
  const byHand = useRef(0);
  const steps = useRef({ waiting: new Set<Promise<void>>(), failed: false });
  // What a saved or kept form had filled in is learned before a new choice is weighed against it.
  const recalled = useRef({ currency: Promise.resolve(), rate: Promise.resolve() });
  /** The currency and date that have no saved rate. */
  const [noRate, setNoRate] = useState<string | null>(null);

  const track = (step: Promise<void>) => {
    const { waiting } = steps.current;
    if (waiting.size === 0) steps.current.failed = false;
    waiting.add(step);
    void step.finally(() => waiting.delete(step));
    return step;
  };

  const readCustomer = (id: number) => queryClient.fetchQuery(entityQuery<Customer>(PARTNERS, String(id))).then((answer) => answer.data);

  const setCurrency = (id: string, shouldDirty: boolean) => {
    if (id === form.getValues('currency_id')) return;
    filled.current.rate = null;
    form.clearErrors(['currency_id', 'exchange_rate']);
    form.setValue('exchange_rate', '', { shouldDirty });
    form.setValue('currency_id', id, { shouldDirty });
  };

  const readRate = async (currency: string, date: string) => {
    const rate = fit((await queryClient.fetchQuery(latestRate(currency, date))).data?.rate ?? '', 2);
    const asked = `${currency} ${date}`;
    setNoRate((before) => (rate === '' ? asked : before === asked ? null : before));
    return rate;
  };

  /** The rate of the form's currency and date, unless one was typed. */
  const bringRate = async (shouldDirty: boolean) => {
    const { currency_id, invoice_date } = form.getValues();
    if (!currency_id || !invoice_date || currency_id === String(base?.id)) return;
    const [rate] = await Promise.all([readRate(currency_id, invoice_date).catch(() => null), recalled.current.rate]);
    const now = form.getValues();
    if (now.currency_id !== currency_id || now.invoice_date !== invoice_date) return;
    const mine = now.exchange_rate === '' || now.exchange_rate === filled.current.rate;
    if (rate === null) {
      if (!mine) return;
      steps.current.failed = true;
      form.setError('exchange_rate', { type: 'server', message: t('invoices.form.rateUnread') });
      return;
    }
    if (mine) {
      form.setValue('exchange_rate', rate, { shouldDirty, shouldValidate: form.formState.isSubmitted });
      filled.current.rate = rate;
    } else if (now.exchange_rate === rate) filled.current.rate = rate;
  };

  return {
    noRate,
    /** A customer was chosen; `untouched` for the one of the address, which changes nothing the user typed. */
    customer: (id: number, untouched = false) => {
      const hand = byHand.current;
      const bring = async () => {
        let own: Currency | undefined;
        try {
          const [{ currency }] = await Promise.all([readCustomer(id), recalled.current.currency]);
          own = currencies.find((c) => c.id === currency?.id);
        } catch {
          if (form.getValues('partner_id') !== id || hand !== byHand.current) return;
          steps.current.failed = true;
          form.setError('currency_id', { type: 'server', message: t('invoices.form.currencyUnread') });
          return;
        }
        if (form.getValues('partner_id') !== id || hand !== byHand.current) return;
        if (own) setCurrency(String(own.id), !untouched);
        else if (base && filled.current.currency === form.getValues('currency_id')) setCurrency(String(base.id), !untouched);
        filled.current.currency = own ? String(own.id) : null;
        await bringRate(!untouched);
      };
      void track(bring());
    },
    /** A currency was chosen by hand. */
    currency: (id: string) => {
      byHand.current += 1;
      setCurrency(id, true);
      void track(bringRate(true));
    },
    /** Another invoice date. */
    date: () => void track(bringRate(true)),
    /** A saved or kept form: learns what its customer brought, and changes nothing it holds. */
    recall: ({ partner_id, currency_id, invoice_date, exchange_rate }: InvoiceForm) => {
      const currency = async () => {
        const own = partner_id === null ? null : await readCustomer(partner_id).catch(() => null);
        if (String(own?.currency?.id) === currency_id) filled.current.currency = currency_id;
      };
      const rate = async () => {
        if (exchange_rate === '' || !invoice_date || currency_id === String(base?.id)) return;
        if ((await readRate(currency_id, invoice_date).catch(() => null)) === exchange_rate) filled.current.rate = exchange_rate;
      };
      recalled.current = { currency: currency(), rate: rate() };
      // Kept while its rate was still on its way.
      if (exchange_rate === '') void track(bringRate(true));
    },
    waiting: () => steps.current.waiting.size > 0,
    /** Waits for what was asked; false when an answer the form needs did not come, which its field says. */
    ready: async () => {
      while (steps.current.waiting.size > 0) await Promise.all(steps.current.waiting);
      return !steps.current.failed;
    },
  };
}

export type Brought = ReturnType<typeof useBrought>;
