import { RiAddLine, RiDeleteBinLine, RiEditLine } from '@remixicon/react';
import { useId, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { useLocation, useNavigate, useSearchParams } from 'react-router';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import type { Column } from '@/components/shared/data-table/data-table';
import { DataTable } from '@/components/shared/data-table/data-table';
import { rowOrFirst } from '@/components/shared/data-table/row-focus';
import { FilterBar } from '@/components/shared/filter-bar';
import { PaneHeader } from '@/components/shared/layout/list-page';
import { StateBlock } from '@/components/shared/state-block';
import { toast } from '@/components/shared/toast';
import * as Button from '@/components/ui/button';
import { ApiError } from '@/lib/api';
import { formatDate } from '@/lib/date';
import { ratesQueryKey, useDeleteRate, type Currency, type Rate } from './api';
import { RateDialog } from './RateDialog';

// The end pane of S2-03: the chosen currency's rates, newest first, 25 a page, with "سعر جديد" above
// them and the date-range filter (`filter[date_from]`, `filter[date_to]`, which only this list sends);
// row menu "تعديل" and "حذف" (after a ConfirmDialog). The base currency has no rates: the pane says
// it counts at 1, with no button (V-08). On a phone the pane is the page of `/currencies/:id/rates`,
// with a back arrow to the currencies. A read-only company sees the rates without a button or menu.

/** The parameters of this list's filter: the currencies list refuses them, so each list sends its own. */
export const RATE_FILTERS = ['filter[date_from]', 'filter[date_to]'];

/** The rates table of the page, by its name: two lists on one page share row ids. */
const rateRow = (caption: string, id: number) => document.querySelector<HTMLElement>(`table[aria-label="${caption}"] tr[data-row-id="${id}"]`);

export function RatesPane({ currency, loading, failed, manage }: { currency: Currency | undefined; loading: boolean; failed?: { retry: () => void; retrying: boolean }; manage: boolean }) {
  const { t } = useTranslation();
  const heading = useId();
  const { search, state } = useLocation();
  const navigate = useNavigate();
  const [address, setAddress] = useSearchParams();
  const [editing, setEditing] = useState<{ rate?: Rate } | null>(null);
  // The question stays while its dialog closes, so the closing dialog keeps its words and the focus its row.
  const [asking, setAsking] = useState<{ rate: Rate; open: boolean } | null>(null);
  const [rangeError, setRangeError] = useState<string | undefined>();
  const remove = useDeleteRate();
  const caption = t('currencies.rates.caption');

  // Opened from the list on a phone, back is a step back in history, so the system back leaves the screen.
  const fromList = (state as { fromList?: boolean } | null)?.fromList === true;
  const back = { to: `/currencies${search}`, label: t('currencies.rates.back'), onClick: fromList ? () => void navigate(-1) : undefined };
  const header = (title: string, action?: ReactNode) => <PaneHeader id={heading} title={title} back={back} action={action} />;

  if (!currency) {
    return (
      <section aria-labelledby={heading} className='flex flex-col gap-4'>
        {header(t('currencies.rates.caption'))}
        {loading ? (
          <StateBlock state='loading' shape='table' />
        ) : failed ? (
          <StateBlock state='error' message={t('currencies.rates.loadError')} onRetry={failed.retry} retrying={failed.retrying} />
        ) : (
          <StateBlock state='empty' text={t('currencies.rates.choose')} />
        )}
      </section>
    );
  }

  const title = t('currencies.rates.title', { name: currency.name_ar });
  // The base currency counts at 1 and takes no rate (V-08, conventions C2).
  if (currency.is_base) {
    return (
      <section aria-labelledby={heading} className='flex flex-col gap-4'>
        {header(title)}
        <StateBlock state='empty' text={t('currencies.rates.base')} />
      </section>
    );
  }

  const add = (variant: 'filled' | 'stroke') => (
    <Button.Root variant={variant === 'filled' ? 'primary' : 'neutral'} mode={variant} size='small' onClick={() => setEditing({})}>
      <Button.Icon as={RiAddLine} />
      {t('currencies.rates.new')}
    </Button.Root>
  );
  const filtered = RATE_FILTERS.some((name) => address.get(name));
  const clear = () =>
    setAddress(
      (current) => {
        const next = new URLSearchParams(current);
        for (const name of RATE_FILTERS) next.delete(name);
        return next;
      },
      { replace: true },
    );

  const columns: Column<Rate>[] = [
    { key: 'rate_date', header: 'currencies.rates.date', type: 'date', sortable: true, width: 'sm' },
    { key: 'rate', header: 'currencies.rates.rate', type: 'code' },
    { key: 'created_by.name', header: 'currencies.rates.createdBy', type: 'text' },
    { key: 'updated_at', header: 'currencies.rates.updatedAt', type: 'moment' },
  ];
  if (manage) {
    columns.push({
      key: 'actions',
      header: 'currencies.rates.actions',
      type: 'actions',
      actions: () => [
        { key: 'edit', label: 'currencies.rates.edit', icon: RiEditLine, onSelect: (rate) => setEditing({ rate }) },
        { key: 'delete', label: 'currencies.rates.delete', icon: RiDeleteBinLine, tone: 'error', onSelect: (rate) => !remove.isPending && setAsking({ rate, open: true }) },
      ],
    });
  }

  return (
    <section aria-labelledby={heading} className='flex flex-col gap-4'>
      {header(title, manage && add('filled'))}
      <FilterBar fields={[{ kind: 'dateRange', name: 'date', label: 'currencies.rates.range', error: rangeError }]} />
      <DataTable<Rate>
        // A new currency starts on its own first page.
        key={currency.id}
        caption='currencies.rates.caption'
        columns={columns}
        source={{ queryKey: [...ratesQueryKey, currency.id], endpoint: '/api/v1/exchange-rates', params: { 'filter[currency_id]': String(currency.id) } }}
        defaultSort='-rate_date'
        urlFilters={RATE_FILTERS}
        onFilterRefused={(errors) => setRangeError((errors && Object.values(errors)[0]?.[0]) ?? undefined)}
        onRowOpen={manage ? (rate) => setEditing({ rate }) : undefined}
        empty={
          filtered
            ? {
                text: 'currencies.rates.emptyRange',
                action: (
                  <Button.Root variant='neutral' mode='stroke' size='small' onClick={clear}>
                    {t('filters.clear')}
                  </Button.Root>
                ),
              }
            : { text: 'currencies.rates.empty', action: manage && add('stroke') }
        }
      />
      {editing && <RateDialog currency={currency} rate={editing.rate} onClose={() => setEditing(null)} returnFocus={() => (editing.rate ? rateRow(caption, editing.rate.id) : null)} />}
      <ConfirmDialog
        open={asking?.open === true}
        onOpenChange={(open) => {
          if (open) return;
          setAsking((question) => question && { ...question, open: false });
          remove.reset();
        }}
        title={t('currencies.rates.deleteTitle', { date: asking ? formatDate(asking.rate.rate_date) : '' })}
        body={t('currencies.rates.deleteBody')}
        confirmLabel={t('currencies.rates.delete')}
        tone='error'
        onConfirm={async () => {
          await remove.mutateAsync(asking!.rate);
          toast.show({ message: t('currencies.rates.deleted') });
        }}
        // After the delete of the only rate no row is left: the pane's heading.
        returnFocus={() => rowOrFirst(caption, asking?.rate.id) ?? document.getElementById(heading)}
        error={remove.error instanceof ApiError && remove.error.status !== 0 ? remove.error.message : undefined}
      />
    </section>
  );
}
