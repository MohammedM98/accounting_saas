import { RiAddLine, RiArrowLeftSLine, RiFileExcel2Line, RiFilePdf2Line } from '@remixicon/react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useLocation, useNavigate, useSearchParams } from 'react-router';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { isFilterParam } from '@/components/shared/data-table/columns';
import { DataTable } from '@/components/shared/data-table/data-table';
import { FilterBar, type FilterField } from '@/components/shared/filter-bar';
import { TreePage } from '@/components/shared/layout/tree-page';
import { PageHeader } from '@/components/shared/page-header';
import { toast } from '@/components/shared/toast';
import * as Button from '@/components/ui/button';
import * as LinkButton from '@/components/ui/link-button';
import { api, ApiError } from '@/lib/api';
import { lastDays } from '@/lib/date';
import { useCan, useMe } from '@/lib/permissions';
import { accountsQueryKey, useAccountAction, type Account, type Reveal } from './api';
import { accountColumns } from './columns';

// S2-01 Chart of accounts (docs/screens/S2.md) on TreePage: PageHeader ("حساب جديد", the Excel and
// PDF exports), FilterBar (search, type, status opening on "نشط") and DataTable in tree mode: the
// top level first, a group's children when it opens, the flat list of matches with their paths on
// a search. The row menu follows the abilities and the row (no "تعطيل" or "حذف" on a system
// account); a refusal says its message in the dialog, or in a toast for "تفعيل". Enter on a row
// opens "تعديل" for accounts.manage, else the ledger. A return from S2-02 opens the saved account's
// parents and marks it. Each row has its balance and side from the API (`include=balance`) as of the
// balances date of the FilterBar, today in the company's time zone until one is chosen (S2-01 part 2).

const BALANCE_DATE = 'balance_date';
const STATUS = 'filter[is_active]';
const TYPES = ['asset', 'liability', 'equity', 'revenue', 'expense'] as const;

/** The field's own message of a 422 (the row has no field to show it beside), else the server's message. */
function refusal(error: unknown): string | undefined {
  if (!(error instanceof ApiError) || error.status === 0) return undefined;
  return Object.values(error.errors)[0]?.[0] ?? error.message;
}

/** The history state S2-02 is opened with from here, so its "إلغاء" comes back to this entry. */
const FROM_TREE = { fromTree: true };

export function AccountsTreePage() {
  const { t } = useTranslation();
  const can = useCan();
  const navigate = useNavigate();
  const [address, setAddress] = useSearchParams();
  const location = useLocation();
  // A save of S2-02 comes back with the groups to open and the row to mark; they are taken once and
  // dropped from the history entry, so Back or a reload later opens the tree as usual.
  const [reveal] = useState(() => (location.state as { reveal?: Reveal } | null)?.reveal);
  useEffect(() => {
    if (reveal) void navigate({ pathname: location.pathname, search: location.search }, { replace: true, state: null });
    // Once, on the entry the save opened.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);
  const action = useAccountAction();
  const [asking, setAsking] = useState<{ account: Account; action: 'deactivate' | 'delete' } | null>(null);
  const [total, setTotal] = useState<number | null>(null);
  const [exporting, setExporting] = useState(false);
  // A row deleted or switched off leaves the list with its menu: the focus then goes to the tree's first row.
  const gone = useRef(false);

  // The status opens on "نشط" (S2-01 part 6) when the address names none; the table waits for it, so
  // its first call carries it. "الكل" stays in the address as an empty value, so a return keeps it.
  const hasStatus = address.has(STATUS);
  useEffect(() => {
    if (hasStatus) return;
    setAddress(
      (current) => {
        const next = new URLSearchParams(current);
        next.set(STATUS, '1');
        return next;
      },
      { replace: true },
    );
  }, [hasStatus, setAddress]);

  // The balances' date: the one chosen; none means today where the company is, the server's own default,
  // which the filter bar shows.
  const timeZone = useMe().data?.company?.timezone;
  const today = timeZone ? lastDays(1, timeZone).to : undefined;
  const balanceDate = address.get(BALANCE_DATE);
  const source = { queryKey: accountsQueryKey, endpoint: '/api/v1/accounts', params: { include: 'balance', ...(balanceDate && { [BALANCE_DATE]: balanceDate }) } };

  const manage = can('accounts.manage');
  const ledger = can('reports.view');
  const searching = Boolean(address.get('search'));
  // S2-02 opened from here goes back here, to this entry with its filters ("إلغاء").
  const toForm = (path: string) => void navigate(path, { state: FROM_TREE });
  const edit = (account: Account) => toForm(`/accounts/${account.id}/edit`);
  const openLedger = (account: Account) => void navigate(`/reports/general-ledger?account_id=${account.id}`);
  const columns = accountColumns(
    {
      ...(manage && {
        addChild: (account: Account) => toForm(`/accounts/new?parent_id=${account.id}`),
        edit,
        off: (account: Account) => !action.isPending && setAsking({ account, action: 'deactivate' }),
        on: (account: Account) =>
          !action.isPending &&
          action.mutate(
            { account, action: 'activate' },
            {
              onSuccess: () => toast.show({ message: t('accounts.tree.activated', { name: account.name_ar }) }),
              onError: (error) => toast.show({ message: refusal(error) ?? t('accounts.tree.failed'), tone: 'warning' }),
            },
          ),
        remove: (account: Account) => !action.isPending && setAsking({ account, action: 'delete' }),
      }),
      ...(ledger && { ledger: openLedger }),
    },
    searching,
  );

  const fields: FilterField[] = [
    { kind: 'search', label: 'accounts.tree.search' },
    { kind: 'select', name: 'type', label: 'accounts.tree.type', options: TYPES.map((type) => ({ value: type, label: `accounts.types.${type}` })) },
    {
      kind: 'select',
      name: 'is_active',
      label: 'accounts.tree.status',
      keepAll: true,
      options: [
        { value: '1', label: 'status.record.active' },
        { value: '0', label: 'status.record.inactive' },
      ],
    },
    { kind: 'date', param: BALANCE_DATE, label: 'accounts.tree.balanceDate', fallback: today },
  ];

  const clear = () =>
    setAddress(
      (current) => {
        const next = new URLSearchParams(current);
        for (const name of [...next.keys()]) if (isFilterParam(name) || name === BALANCE_DATE) next.delete(name);
        return next;
      },
      { replace: true },
    );

  // The whole chart with the page's filters (not paged), as the server builds the file.
  const exportAs = async (format: 'xlsx' | 'pdf') => {
    if (exporting) return;
    const query = new URLSearchParams({ format });
    for (const [name, value] of address) if (isFilterParam(name) && value !== '') query.set(name, value);
    setExporting(true);
    try {
      await api.download(`/api/v1/accounts/export?${query}`);
    } catch (error) {
      toast.show({ message: refusal(error) ?? t('accounts.tree.exportFailed'), tone: 'warning' });
    } finally {
      setExporting(false);
    }
  };

  const named = asking?.account.name_ar ?? '';
  return (
    <TreePage
      header={
        <PageHeader
          title={t('accounts.tree.title')}
          mainAction={manage ? { label: t('accounts.tree.new'), icon: RiAddLine, href: '/accounts/new', state: FROM_TREE } : undefined}
          actions={[
            { label: t('accounts.tree.exportXlsx'), icon: RiFileExcel2Line, onClick: () => void exportAs('xlsx'), disabled: exporting },
            { label: t('accounts.tree.exportPdf'), icon: RiFilePdf2Line, onClick: () => void exportAs('pdf'), disabled: exporting },
          ]}
        />
      }
      toolbar={<FilterBar fields={fields} />}
      tree={
        hasStatus && (
          <>
            <DataTable<Account>
              caption='accounts.tree.caption'
              columns={columns}
              source={source}
              defaultSort='code'
              urlFilters
              tree={{ param: 'filter[parent_id]', isGroup: (account) => account.is_group, onTotal: setTotal, ...reveal }}
              onRowOpen={manage ? edit : ledger ? openLedger : undefined}
              empty={{
                text: 'accounts.tree.empty',
                action: (
                  <Button.Root variant='neutral' mode='stroke' size='small' onClick={clear}>
                    {t('filters.clear')}
                  </Button.Root>
                ),
              }}
            />
            <ConfirmDialog
              open={asking !== null}
              onOpenChange={(open) => {
                if (open) return;
                setAsking(null);
                action.reset();
              }}
              title={t(asking?.action === 'delete' ? 'accounts.tree.deleteTitle' : 'accounts.tree.deactivateTitle', { name: named })}
              body={t(asking?.action === 'delete' ? 'accounts.tree.deleteBody' : 'accounts.tree.deactivateBody')}
              confirmLabel={t(asking?.action === 'delete' ? 'accounts.tree.delete' : 'accounts.tree.deactivate')}
              tone={asking?.action === 'delete' ? 'error' : 'neutral'}
              onConfirm={async () => {
                const { account, action: name } = asking!;
                await action.mutateAsync({ account, action: name });
                gone.current = true;
                toast.show({ message: t(name === 'delete' ? 'accounts.tree.deleted' : 'accounts.tree.deactivated', { name: account.name_ar }) });
              }}
              error={refusal(action.error)}
              returnFocus={() => {
                const row = gone.current ? document.querySelector<HTMLElement>('tbody tr[tabindex]') : null;
                gone.current = false;
                return row;
              }}
            />
          </>
        )
      }
      count={total !== null && !searching ? t('accounts.tree.count', { count: total }) : undefined}
      footer={
        can('periods.manage') && (
          <LinkButton.Root variant='primary' size='medium' asChild>
            <Link to='/fiscal-years'>
              {t('accounts.tree.next')}
              {/* Forward in a right-to-left page, as S1-13's link to this screen. */}
              <LinkButton.Icon as={RiArrowLeftSLine} aria-hidden />
            </Link>
          </LinkButton.Root>
        )
      }
    />
  );
}
