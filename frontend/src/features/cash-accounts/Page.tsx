import { RiAddLine } from '@remixicon/react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate, useSearchParams } from 'react-router';
import { useShellDefaults } from '@/app/layout/AppShell';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { BASE_PLACES, isFilterParam } from '@/components/shared/data-table/columns';
import { DataTable, type ReportMeta } from '@/components/shared/data-table/data-table';
import { FilterBar, type FilterField } from '@/components/shared/filter-bar';
import { ListPage } from '@/components/shared/layout/list-page';
import { StatsStrip, StatsStripSkeleton, useStatsSwitch } from '@/components/shared/layout/stats-strip';
import { PageHeader } from '@/components/shared/page-header';
import { toast } from '@/components/shared/toast';
import * as Button from '@/components/ui/button';
import { useActiveBranches } from '@/features/branches/api';
import { useActiveCurrencies } from '@/features/currencies/api';
import { ApiError } from '@/lib/api';
import { formatMoney } from '@/lib/money';
import { useCan } from '@/lib/permissions';
import { cashAccountsQueryKey, useCashAccountAction, type CashAccount, type CashAccountAction, type CashAccountsMeta } from './api';
import { CashAccountDialog } from './CashAccountDialog';
import { cashAccountColumns } from './columns';

// S3-04 Cash boxes and bank accounts (docs/screens/S3.md) on the list pattern of S3-01 and S3-03: ListPage
// with PageHeader, FilterBar (search, type, currency, branch, status, all in the address), the switch
// "عرض الإحصاءات", the strip from `meta.stats`, and DataTable (cash boxes first, then by name; the row
// menu); a row, or "تعديل", opens the dialog form in place. "تعطيل" and "حذف" ask first and say their refusal
// in the dialog; "تفعيل" runs at once and says it in a toast. A read-only company keeps the list and loses
// the button and the row menus (V-33). The screen calculates nothing: every balance and total is the API's.

const SOURCE = { queryKey: cashAccountsQueryKey, endpoint: '/api/v1/cash-accounts', params: { include: 'balance' } };
const STATUS = 'filter[is_active]';
const BRANCH = 'filter[branch_id]';

type Meta = ReportMeta & CashAccountsMeta;

/** The field's own message of a 422 (the row has no field to show it beside), else the server's message. */
function refusal(error: unknown): string | undefined {
  if (!(error instanceof ApiError) || error.status === 0) return undefined;
  return Object.values(error.errors)[0]?.[0] || error.message || undefined;
}

export function CashAccountsPage() {
  const { t } = useTranslation();
  const can = useCan();
  const navigate = useNavigate();
  const [address, setAddress] = useSearchParams();
  const shell = useShellDefaults();
  const branches = useActiveBranches();
  const currencies = useActiveCurrencies();
  const action = useCashAccountAction();
  // The dialog form: `{}` for a new one, the row for an edit.
  const [editing, setEditing] = useState<{ box?: CashAccount } | null>(null);
  // The question stays while its dialog closes, so the closing dialog keeps its words and the focus its row.
  const [asking, setAsking] = useState<{ box: CashAccount; action: 'deactivate' | 'delete'; open: boolean } | null>(null);
  const [answer, setAnswer] = useState<{ meta: Meta | null; loading: boolean }>({ meta: null, loading: false });
  const [showStats, statsSwitch] = useStatsSwitch('cash-accounts');
  const table = useRef<HTMLDivElement>(null);

  const manage = can('cash-accounts.manage');

  // The list opens on "نشط" (part 6) and on the shell's branch, which it follows while it is open (S1-06
  // part 2). Both are written into the address, "الكل" as an empty value; the table waits for them.
  const hasDefaults = address.has(STATUS) && address.has(BRANCH);
  const ready = !branches.isLoading;
  const shellBranch = shell.filters[BRANCH] ?? '';
  const written = useRef<string | null>(null);
  useEffect(() => {
    if (!ready) return;
    const switched = written.current !== null && written.current !== shellBranch;
    written.current = shellBranch;
    if (hasDefaults && !switched) return;
    setAddress(
      (current) => {
        const next = new URLSearchParams(current);
        if (!next.has(STATUS)) next.set(STATUS, '1');
        if (switched || !next.has(BRANCH)) next.set(BRANCH, shellBranch);
        return next;
      },
      { replace: true },
    );
  }, [hasDefaults, ready, shellBranch, setAddress]);

  const run = (box: CashAccount, name: CashAccountAction) =>
    action.mutateAsync({ box, action: name }).then(() => toast.show({ message: t(`cashAccounts.list.${name}d`, { name: box.name }) }));
  const edit = (box: CashAccount) => setEditing({ box });
  // The ledger for the shell's year; without one S2-09 asks for the dates.
  const openLedger = (box: CashAccount) => {
    const query = new URLSearchParams({ account_id: String(box.account.id) });
    const { 'filter[date_from]': from, 'filter[date_to]': to } = shell.filters;
    if (from && to) {
      query.set('date_from', from);
      query.set('date_to', to);
    }
    void navigate(`/reports/general-ledger?${query}`);
  };
  const columns = cashAccountColumns(
    manage
      ? {
          edit,
          ledger: can('reports.view') ? openLedger : undefined,
          off: (box) => !action.isPending && setAsking({ box, action: 'deactivate', open: true }),
          on: (box) => !action.isPending && void run(box, 'activate').catch((error: unknown) => toast.show({ message: refusal(error) ?? t('cashAccounts.list.failed'), tone: 'warning' })),
          remove: (box) => !action.isPending && setAsking({ box, action: 'delete', open: true }),
        }
      : null,
  );
  // Opened from the row menu, the opener is gone: the row takes the focus, or the first row when it left the list.
  const rowOf = (box: CashAccount | undefined) =>
    (box && table.current?.querySelector<HTMLElement>(`tr[data-row-id="${box.id}"]`)) || table.current?.querySelector<HTMLElement>('tbody tr[tabindex]') || null;

  const fields: FilterField[] = [
    { kind: 'search', label: 'cashAccounts.list.search' },
    { kind: 'select', name: 'type', label: 'cashAccounts.list.type', options: (['cash', 'bank'] as const).map((value) => ({ value, label: `cashAccounts.list.types.${value}` })) },
    { kind: 'select', name: 'currency_id', label: 'cashAccounts.list.currency', options: (currencies.data ?? []).map((currency) => ({ value: String(currency.id), text: currency.code })) },
    { kind: 'select', name: 'branch_id', label: 'cashAccounts.list.branch', keepAll: true, options: (branches.data ?? []).map((branch) => ({ value: String(branch.id), text: branch.name })) },
    {
      kind: 'select',
      name: 'is_active',
      label: 'cashAccounts.list.status',
      keepAll: true,
      options: [
        { value: '1', label: 'status.record.active' },
        { value: '0', label: 'status.record.inactive' },
      ],
    },
  ];

  // A filter beyond "نشط" and the shell's branch: only then is the empty list a search with no match.
  const defaults: Record<string, string> = { [STATUS]: '1', [BRANCH]: shellBranch };
  const narrowed = [...address].some(([name, value]) => isFilterParam(name) && value !== '' && value !== defaults[name]);
  const clear = () =>
    setAddress(
      (current) => {
        const next = new URLSearchParams(current);
        for (const name of [...next.keys()]) if (isFilterParam(name)) next.delete(name);
        // Back to the defaults in one step, so the table stays in place.
        for (const [name, value] of Object.entries(defaults)) next.set(name, value);
        return next;
      },
      { replace: true },
    );
  const newBox = () => setEditing({});

  // The strip: the API's three figures in the base currency, each as of today. The cheques' figure opens
  // S3-16 filtered to in hand from PK-08 on.
  const stats = answer.meta?.stats;
  const unit = answer.meta?.currency_code;
  const places = (unit ? BASE_PLACES[unit] : undefined) ?? 4;
  const strip =
    showStats &&
    (stats ? (
      <StatsStrip
        label={t('cashAccounts.list.stats')}
        figures={(['cash_total', 'bank_total', 'cheques_in_hand_total'] as const).map((key) => ({
          key,
          label: t(`cashAccounts.list.${key}`),
          value: formatMoney(stats[key].value, places),
          unit,
          note: t('cashAccounts.list.asOfToday'),
        }))}
      />
    ) : (
      answer.loading && <StatsStripSkeleton count={3} />
    ));

  const deleting = asking?.action === 'delete';
  const name = asking?.box.name ?? '';
  return (
    <ListPage
      header={<PageHeader title={t('cashAccounts.list.title')} mainAction={manage ? { label: t('cashAccounts.list.new'), icon: RiAddLine, onClick: newBox } : undefined} />}
      toolbar={
        <>
          <FilterBar fields={fields} />
          {statsSwitch}
        </>
      }
      strip={strip}
      table={
        hasDefaults && (
          <div ref={table}>
            <DataTable<CashAccount>
              caption='cashAccounts.list.title'
              columns={columns}
              source={SOURCE}
              defaultSort='type'
              urlFilters
              onRowOpen={manage ? edit : undefined}
              onMeta={(meta, loading) => setAnswer({ meta: meta as Meta | null, loading })}
              empty={{
                text: narrowed ? 'cashAccounts.list.noMatch' : 'cashAccounts.list.empty',
                action: narrowed ? (
                  <Button.Root variant='neutral' mode='stroke' size='small' onClick={clear}>
                    {t('filters.clear')}
                  </Button.Root>
                ) : (
                  manage && (
                    <Button.Root variant='primary' mode='filled' size='small' onClick={newBox}>
                      <Button.Icon as={RiAddLine} />
                      {t('cashAccounts.list.new')}
                    </Button.Root>
                  )
                ),
              }}
            />
            {editing && <CashAccountDialog box={editing.box} onClose={() => setEditing(null)} returnFocus={() => rowOf(editing.box)} />}
            <ConfirmDialog
              open={asking?.open === true}
              onOpenChange={(open) => {
                if (open) return;
                setAsking((question) => question && { ...question, open: false });
                action.reset();
              }}
              title={t(deleting ? 'cashAccounts.list.deleteTitle' : 'cashAccounts.list.deactivateTitle', { name })}
              body={t(deleting ? 'cashAccounts.list.deleteBody' : 'cashAccounts.list.deactivateBody')}
              confirmLabel={t(deleting ? 'cashAccounts.list.delete' : 'cashAccounts.list.deactivate')}
              tone={deleting ? 'error' : 'neutral'}
              onConfirm={() => run(asking!.box, asking!.action)}
              error={refusal(action.error)}
              returnFocus={() => rowOf(asking?.box)}
            />
          </div>
        )
      }
    />
  );
}
