import { useQueryClient } from '@tanstack/react-query';
import { useEffect, type KeyboardEvent } from 'react';
import { useFormContext, useWatch } from 'react-hook-form';
import { LinesEditor, type LineColumn } from '@/components/shared/lines-editor';
import { api } from '@/lib/api';
import type { Money } from '@/lib/money';
import { ratesQueryKey, type Currency } from '@/features/currencies/api';
import type { JournalPreview } from './api';
import { emptyLine, lineCurrency, takesPartner, type EntryForm, type FormLine } from './schema';

// The lines of S2-06 (parts 1.4, 2 and 7): account, partner (under the account, only on a line whose account is a control
// account, from the active parties of that account; another account empties it, V-15), cost center, description, currency, the rate (only on a
// line not in the base currency), debit and credit, then the base debit and credit the last preview gave.
// Picking an account sets the line's currency to the account's, else the base; a new currency takes the
// latest rate on or before the entry's date (`GET /api/v1/exchange-rates/latest`), or none, which the user
// types. An amount typed on one side empties the other (V-10), and takes at most the currency's places
// (decision 95). `=` on a base-currency line with both sides empty fills the preview's difference, when that
// side is the one that balances the entry and the preview has no rounding line. Nothing is calculated here.

type Side = 'debit' | 'credit';
const WATCHED = /^lines\.(\d+)\.(account_id|currency_id|debit|credit)$/;

export type EntryLinesProps = {
  currencies: Currency[];
  preview: JournalPreview | undefined;
  /** The preview answers the lines as they are now: `=` and the base cells wait for it. */
  current: boolean;
  /** The server's errors of the last refusal (`lines.n.field`). */
  errors: Record<string, string[]> | undefined;
};

export function EntryLines({ currencies, preview, current, errors }: EntryLinesProps) {
  const queryClient = useQueryClient();
  const { watch, getValues, setValue } = useFormContext<EntryForm>();
  const lines = useWatch<EntryForm, 'lines'>({ name: 'lines' });
  const base = currencies.find((currency) => currency.is_base);

  useEffect(() => {
    const dirty = { shouldDirty: true };
    /** The line's side, and the other one emptied. */
    const other = (index: number, side: Side) => {
      const opposite = side === 'debit' ? 'credit' : 'debit';
      if (getValues(`lines.${index}.${opposite}`)) setValue(`lines.${index}.${opposite}`, '', dirty);
    };
    const latest = (id: string, date: string) =>
      queryClient.fetchQuery({
        queryKey: [...ratesQueryKey, 'latest', id, date],
        queryFn: () => api.get<{ data: { rate: Money } | null }>(`/api/v1/exchange-rates/latest?${new URLSearchParams({ currency_id: id, date }).toString()}`),
      });
    /**
     * The latest rate of the entry's date onto the line, while it still has that currency and its rate is
     * `kept` (empty, or the one filled before); a rate typed meanwhile stays. No rate: the field stays for
     * the user to type (S2-03 part 5).
     */
    const fillRate = (index: number, kept: Money | null) => {
      const id = getValues(`lines.${index}.currency_id`);
      const date = getValues('entry_date');
      const currency = currencies.find((c) => String(c.id) === id);
      if (!currency || currency.is_base || !date) return;
      latest(id, date)
        .then((answer) => {
          const now = getValues(`lines.${index}.exchange_rate`);
          if (answer.data && getValues(`lines.${index}.currency_id`) === id && (now || null) === kept) setValue(`lines.${index}.exchange_rate`, answer.data.rate, dirty);
        })
        .catch(() => undefined);
    };
    const currencyChanged = (index: number) => {
      setValue(`lines.${index}.exchange_rate`, null, dirty);
      fillRate(index, null);
    };
    /** A new date: each rate that is still the latest of the old date (or empty) becomes the new date's. */
    const dateChanged = (previous: string) => {
      getValues('lines').forEach((line, index) => {
        const filled = queryClient.getQueryData<{ data: { rate: Money } | null }>([...ratesQueryKey, 'latest', line.currency_id, previous])?.data?.rate ?? null;
        const rate = line.exchange_rate || null;
        if (rate === null || rate === filled) fillRate(index, rate);
      });
    };
    const accountPicked = (index: number) => {
      const account = getValues(`lines.${index}.account`);
      // The partner was one of the old account's parties.
      if (getValues(`lines.${index}.partner_id`) !== null) {
        setValue(`lines.${index}.partner`, null);
        setValue(`lines.${index}.partner_id`, null, dirty);
      }
      if (!account || !('currency' in account) || !base) return;
      const own = account.currency ?? null;
      const id = String(own?.id ?? base.id);
      if (id === getValues(`lines.${index}.currency_id`)) return;
      // A currency switched off since is still the account's: its id is sent, with the base's places shown.
      const active = own && currencies.some((c) => c.id === own.id);
      setValue(`lines.${index}.currency`, own && !active ? { ...own, decimal_places: base.decimal_places } : null);
      setValue(`lines.${index}.currency_id`, id, dirty);
      currencyChanged(index);
    };
    let date = getValues('entry_date');
    // Only what the user typed or picked: the values this effect sets come back without a `type`.
    const subscription = watch((values, { name, type }) => {
      if (name === 'entry_date' && values.entry_date !== date) {
        const previous = date;
        date = values.entry_date ?? '';
        if (previous && date) dateChanged(previous);
        return;
      }
      const match = type === 'change' && name ? WATCHED.exec(name) : null;
      if (!match) return;
      const index = Number(match[1]);
      const field = match[2]!;
      if (field === 'debit' || field === 'credit') {
        if (getValues(`lines.${index}.${field}`)) other(index, field);
      } else if (field === 'currency_id') currencyChanged(index);
      else accountPicked(index);
    });
    return () => subscription.unsubscribe();
  }, [watch, getValues, setValue, currencies, base, queryClient]);

  const onCellKeyDown = (event: KeyboardEvent, index: number, key: string) => {
    if (event.key !== '=' || (key !== 'debit' && key !== 'credit')) return;
    event.preventDefault();
    const line = getValues(`lines.${index}`);
    // Both sides empty: the difference counts an amount the line already holds, and filling over it would not balance.
    if (!preview || !current || preview.rounding_line || !base || line.debit || line.credit || lineCurrency(line, currencies).id !== base.id) return;
    // The preview's difference is debit − credit: a positive one is owed on the credit side.
    const owed: Side = preview.difference.startsWith('-') ? 'debit' : 'credit';
    const [whole = '0', fraction = ''] = preview.difference.replace(/^-/, '').split('.');
    if (key !== owed || !/[1-9]/.test(whole + fraction)) return;
    // The base amounts have the base's places; only the API's trailing zeros are dropped.
    const places = base.decimal_places;
    setValue(`lines.${index}.${key}`, places ? `${whole}.${fraction.slice(0, places).padEnd(places, '0')}` : whole, { shouldDirty: true });
  };

  // A currency a line keeps that is switched off is offered too, so its select is never blank.
  const kept = (lines ?? []).flatMap((line) => (line.currency && !currencies.some((c) => c.id === line.currency!.id) ? [line.currency] : []));
  const options = [...currencies, ...kept.filter((c, i) => kept.findIndex((k) => k.id === c.id) === i)].map((c) => ({ value: String(c.id), label: c.code }));
  const currency = (line: FormLine) => lineCurrency(line, currencies);
  const baseCurrency = () => base ?? { code: '', decimal_places: 2 };
  // A zero side is left empty, so each line shows its one base amount.
  const fromPreview = (index: number, side: 'base_debit' | 'base_credit') => {
    if (!current) return null;
    const amount = preview?.lines.find((line) => line.line_no === index + 1)?.[side];
    return amount && /[1-9]/.test(amount) ? amount : null;
  };

  const columns: LineColumn<FormLine>[] = [
    {
      key: 'account_id',
      header: 'journal.form.account',
      width: 'lg',
      control: { type: 'picker', endpoint: '/api/v1/accounts', params: { 'filter[postable]': '1', 'filter[exclude_reserved]': '1' }, display: { code: 'code', name: 'name_ar' }, entity: 'account' },
    },
    {
      key: 'partner_id',
      header: 'journal.form.partner',
      width: 'md',
      visible: takesPartner,
      under: true,
      control: {
        type: 'picker',
        endpoint: '/api/v1/partners',
        params: (line) => ({ 'filter[control_account_id]': String(line.account_id), 'filter[is_active]': '1' }),
        display: { code: 'code', name: 'name' },
        entity: 'partner',
      },
    },
    {
      key: 'cost_center_id',
      header: 'journal.form.costCenter',
      width: 'md',
      control: { type: 'picker', endpoint: '/api/v1/cost-centers', params: { 'filter[postable]': '1' }, display: { code: 'code', name: 'name' }, entity: 'cost_center' },
    },
    { key: 'description', header: 'journal.form.lineDescription', width: 'fill', control: { type: 'text' } },
    { key: 'currency_id', header: 'journal.form.currency', width: 'xs', control: { type: 'select', options } },
    { key: 'exchange_rate', header: 'journal.form.rate', width: 'sm', control: { type: 'text', ltr: true }, visible: (line) => currency(line).id !== base?.id },
    { key: 'debit', header: 'journal.form.debit', width: 'sm', control: { type: 'money', currency, strictPlaces: true } },
    { key: 'credit', header: 'journal.form.credit', width: 'sm', control: { type: 'money', currency, strictPlaces: true } },
    { key: 'base_debit', header: 'journal.form.baseDebit', width: 'sm', readOnly: true, control: { type: 'money', currency: baseCurrency }, value: (_, index) => fromPreview(index, 'base_debit') },
    { key: 'base_credit', header: 'journal.form.baseCredit', width: 'sm', readOnly: true, control: { type: 'money', currency: baseCurrency }, value: (_, index) => fromPreview(index, 'base_credit') },
  ];

  return <LinesEditor<FormLine> name='lines' caption='journal.form.lines' columns={columns} newLine={() => emptyLine(base)} minLines={1} errors={errors} onCellKeyDown={onCellKeyDown} />;
}
