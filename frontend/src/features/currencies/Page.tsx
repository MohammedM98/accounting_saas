import { RiAddLine, RiCheckboxCircleLine, RiEditLine, RiForbidLine } from '@remixicon/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useLocation, useNavigate, useParams } from 'react-router';
import type { Column, RowAction } from '@/components/shared/data-table/data-table';
import { DataTable } from '@/components/shared/data-table/data-table';
import { FilterBar } from '@/components/shared/filter-bar';
import { usePhone } from '@/components/shared/layout/form-page';
import { ListPage } from '@/components/shared/layout/list-page';
import { PageHeader } from '@/components/shared/page-header';
import { toast } from '@/components/shared/toast';
import { useCan } from '@/lib/permissions';
import { FailureAlert } from '@/features/auth/failure';
import { currenciesQueryKey, useCurrency, useCurrencySwitch, type Currency } from './api';
import { CurrencyDialog } from './CurrencyDialog';
import { RATE_FILTERS, RatesPane } from './RatesPane';

// S2-03 Currencies and exchange rates (docs/screens/S2.md) on ListPage with two panes: the currencies,
// sorted by code and filtered by status, then the chosen currency's rates (RatesPane). The choice is
// the address, `/currencies/:id/rates`: on a wide screen a row, or Up and Down, choose in place (the
// address replaced, so Back leaves the screen); on a phone the row opens the rates as their own page.
// The base currency carries the badge "عملة الأساس" and has no "تعطيل" (V-09, PK-04 point 16).
// A refused switch shows at the top. A read-only company sees both panes with no button or menu.

const SOURCE = { queryKey: currenciesQueryKey, endpoint: '/api/v1/currencies' };
/** The parameter of this list's filter: the rates list refuses it. */
const FILTERS = ['filter[is_active]'];

export function CurrenciesPage() {
  const { t } = useTranslation();
  const can = useCan();
  const phone = usePhone();
  const navigate = useNavigate();
  const { search } = useLocation();
  const { id } = useParams();
  const chosen = useCurrency(id);
  const flip = useCurrencySwitch();
  // The dialog form: `{}` for a new currency, the row for an edit.
  const [editing, setEditing] = useState<{ currency?: Currency } | null>(null);
  const manage = can('currencies.manage');
  const caption = t('currencies.list.caption');

  // The status filter stays; a date range belongs to one currency's rates. A switch's failure belongs to the list.
  const choose = (currency: Currency) => {
    const params = new URLSearchParams(search);
    for (const name of RATE_FILTERS) params.delete(name);
    const query = params.toString();
    flip.reset();
    void navigate(`/currencies/${currency.id}/rates${query ? `?${query}` : ''}`, { replace: !phone, state: phone ? { fromList: true } : undefined });
  };
  // A choice made while a switch runs is ignored; each answers in a toast.
  const turn = (currency: Currency, on: boolean) =>
    !flip.isPending &&
    flip.mutate({ currency, on }, { onSuccess: () => toast.show({ message: t(on ? 'currencies.list.activated' : 'currencies.list.deactivated', { name: currency.name_ar }) }) });

  const columns: Column<Currency>[] = [
    { key: 'code', header: 'currencies.list.code', type: 'code', sortable: true, width: 'xs' },
    { key: 'name_ar', header: 'currencies.list.name', type: 'text', tag: (currency) => (currency.is_base ? 'currencies.list.base' : null) },
    { key: 'latest_rate', header: 'currencies.list.latestRate', type: 'code' },
    { key: 'latest_rate_date', header: 'currencies.list.latestRateDate', type: 'date' },
    { key: 'symbol', header: 'currencies.list.symbol', type: 'text' },
    { key: 'decimal_places', header: 'currencies.list.places', type: 'code' },
    { key: 'is_active', header: 'currencies.list.status', type: 'status', status: 'record' },
  ];
  if (manage) {
    columns.push({
      key: 'actions',
      header: 'currencies.list.actions',
      type: 'actions',
      actions: (currency) => {
        const items: (RowAction<Currency> | false)[] = [
          { key: 'edit', label: 'currencies.list.edit', icon: RiEditLine, onSelect: (row) => setEditing({ currency: row }) },
          // The base currency always stays active (V-09).
          !currency.is_base &&
            (currency.is_active
              ? { key: 'off', label: 'currencies.list.deactivate', icon: RiForbidLine, onSelect: (row) => turn(row, false) }
              : { key: 'on', label: 'currencies.list.activate', icon: RiCheckboxCircleLine, onSelect: (row) => turn(row, true) }),
        ];
        return items.filter((item): item is RowAction<Currency> => item !== false);
      },
    });
  }

  // `base_currency_locked` (a list read before the base moved), offline or a 500: at the top.
  const failure = flip.error ?? null;

  return (
    <ListPage
      header={
        <PageHeader
          title={t('currencies.list.title')}
          mainAction={manage ? { label: t('currencies.list.new'), icon: RiAddLine, onClick: () => setEditing({}) } : undefined}
        />
      }
      message={failure && <FailureAlert error={failure} />}
      toolbar={
        <FilterBar
          fields={[
            {
              kind: 'select',
              name: 'is_active',
              label: 'currencies.list.status',
              options: [
                { value: '1', label: 'status.record.active' },
                { value: '0', label: 'status.record.inactive' },
              ],
            },
          ]}
        />
      }
      table={
        <>
          <DataTable<Currency>
            caption='currencies.list.caption'
            columns={columns}
            source={SOURCE}
            perPage={100}
            defaultSort='code'
            urlFilters={FILTERS}
            selected={id ?? null}
            onRowOpen={choose}
            empty={{ text: 'currencies.list.empty' }}
          />
          {editing && (
            <CurrencyDialog
              currency={editing.currency}
              onClose={() => setEditing(null)}
              returnFocus={() => (editing.currency ? document.querySelector<HTMLElement>(`table[aria-label="${caption}"] tr[data-row-id="${editing.currency.id}"]`) : null)}
            />
          )}
        </>
      }
      side={
        <RatesPane
          currency={chosen.data}
          loading={id !== undefined && chosen.isPending}
          failed={chosen.isError ? { retry: () => void chosen.refetch(), retrying: chosen.isFetching } : undefined}
          manage={manage}
        />
      }
      phonePane={id === undefined ? 'table' : 'side'}
    />
  );
}
