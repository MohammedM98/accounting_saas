import { RiAddLine, RiFileExcel2Line } from '@remixicon/react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useSearchParams } from 'react-router';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { BASE_PLACES, isFilterParam } from '@/components/shared/data-table/columns';
import { DataTable, type BulkAction, type ReportMeta } from '@/components/shared/data-table/data-table';
import { FilterBar, type FilterField } from '@/components/shared/filter-bar';
import { ListPage } from '@/components/shared/layout/list-page';
import { StatsStrip, StatsStripSkeleton, useStatsSwitch, type StatFigure } from '@/components/shared/layout/stats-strip';
import { PageHeader } from '@/components/shared/page-header';
import { toast } from '@/components/shared/toast';
import * as Button from '@/components/ui/button';
import { api, ApiError } from '@/lib/api';
import { formatMoney } from '@/lib/money';
import { useCan } from '@/lib/permissions';
import { useActiveCurrencies } from '@/features/currencies/api';
import { partnersQueryKey, usePartnerAction, type PartnerAction, type PartnerRow, type PartnersMeta } from './api';
import { partnerColumns, type Kind } from './columns';

// S3-01 Parties list (docs/screens/S3.md), on ListPage like S1-08 and S2-01: PageHeader (the kind's
// "جديد", "تصدير"), FilterBar (search, kind, status, currency, over the credit limit, all in the
// address), the switch "عرض الإحصاءات", the statistics strip from `meta.stats`, and DataTable (name
// first, server sort and pages, the row menu, the bulk bar with "تصدير" only). The kind comes from the
// address's `kind`, which the sidebar's "العملاء" and "الموردون" set: it names the page, its main
// button and the columns and figures it hides (decision 146). A row opens S3-02 for partners.manage,
// and nothing for anyone else until S3-18 exists (PK-08). The screen calculates nothing: every
// balance, side, count and total is the API's.

const SOURCE_KEY = partnersQueryKey;
const STATUS = 'filter[is_active]';
const OVER_LIMIT = 'filter[over_limit]';

/** The field's own message of a 422 (the export's row limit), else the server's message. */
function refusal(error: unknown): string | undefined {
  if (!(error instanceof ApiError) || error.status === 0) return undefined;
  // A failure that is not the API's JSON (a 502 page) has no message: the screen's own words then.
  return Object.values(error.errors)[0]?.[0] || error.message || undefined;
}

const kindOf = (value: string | null): Kind => (value === 'customer' || value === 'supplier' ? value : null);

export function PartnersListPage() {
  const { t } = useTranslation();
  const can = useCan();
  const navigate = useNavigate();
  const [address, setAddress] = useSearchParams();
  const currencies = useActiveCurrencies();
  const action = usePartnerAction();
  const [asking, setAsking] = useState<{ partner: PartnerRow; action: 'deactivate' | 'delete' } | null>(null);
  const [exporting, setExporting] = useState(false);
  const [answer, setAnswer] = useState<{ meta: (ReportMeta & PartnersMeta) | null; loading: boolean }>({ meta: null, loading: false });
  const [showStats, statsSwitch] = useStatsSwitch('partners');

  const kind = kindOf(address.get('kind'));
  const word = kind ?? 'all';
  const manage = can('partners.manage');
  const newHref = `/partners/new${kind ? `?kind=${kind}` : ''}`;

  // The status opens on "نشط" (part 6) when the address names none; the table waits for it, so its first
  // call carries it. "الكل" stays in the address as an empty value, so a return keeps it.
  // The suppliers' page has no credit-limit filter (decision 146): one left from another kind goes, or it
  // would narrow the list and its file unseen.
  const hasStatus = address.has(STATUS);
  const staleLimit = kind === 'supplier' && address.has(OVER_LIMIT);
  useEffect(() => {
    if (hasStatus && !staleLimit) return;
    setAddress(
      (current) => {
        const next = new URLSearchParams(current);
        if (!next.has(STATUS)) next.set(STATUS, '1');
        if (next.get('kind') === 'supplier') next.delete(OVER_LIMIT);
        return next;
      },
      { replace: true },
    );
  }, [hasStatus, staleLimit, setAddress]);

  // `n` opens the kind's "جديد" when the focus is not in a field, a dialog or a menu (part 7).
  useEffect(() => {
    if (!manage) return;
    const onKey = (event: KeyboardEvent) => {
      // The key itself, so the Arabic layout (ى) and Caps Lock open it too.
      if ((event.code !== 'KeyN' && event.key.toLowerCase() !== 'n') || event.ctrlKey || event.metaKey || event.altKey || event.repeat || event.defaultPrevented) return;
      if (event.target instanceof Element && event.target.closest('input, textarea, select, [contenteditable="true"], [role="dialog"], [role="alertdialog"], [role="menu"], [role="listbox"], [role="combobox"]')) return;
      event.preventDefault();
      void navigate(newHref);
    };
    document.addEventListener('keydown', onKey);
    return () => document.removeEventListener('keydown', onKey);
  }, [manage, navigate, newHref]);

  const run = (partner: PartnerRow, name: PartnerAction) =>
    action.mutateAsync({ partner, action: name }).then(() => toast.show({ message: t(`partners.list.${name}d`, { name: partner.name }) }));

  const columns = partnerColumns(
    kind,
    manage
      ? {
          edit: (partner) => void navigate(`/partners/${partner.id}/edit`),
          off: (partner) => !action.isPending && setAsking({ partner, action: 'deactivate' }),
          on: (partner) => !action.isPending && run(partner, 'activate').catch((error: unknown) => toast.show({ message: refusal(error) ?? t('partners.list.failed'), tone: 'warning' })),
          remove: (partner) => !action.isPending && setAsking({ partner, action: 'delete' }),
        }
      : null,
  );

  const fields: FilterField[] = [
    { kind: 'search', label: 'partners.list.search' },
    {
      kind: 'select',
      name: 'kind',
      param: 'kind',
      label: 'partners.list.kind',
      options: (['customer', 'supplier'] as const).map((value) => ({ value, label: `partners.list.kinds.${value}` })),
    },
    {
      kind: 'select',
      name: 'is_active',
      label: 'partners.list.status',
      keepAll: true,
      options: [
        { value: '1', label: 'status.record.active' },
        { value: '0', label: 'status.record.inactive' },
      ],
    },
    { kind: 'select', name: 'currency_id', label: 'partners.list.currency', options: (currencies.data ?? []).map((currency) => ({ value: String(currency.id), text: currency.code })) },
    // The credit limit is a customer's (decision 146).
    ...(kind === 'supplier' ? [] : [{ kind: 'toggle', name: 'over_limit', label: 'partners.list.overLimitFilter' } as FilterField]),
  ];

  // A filter beyond the default "نشط": only then is the empty list a search with no match.
  const narrowed = [...address].some(([name, value]) => isFilterParam(name) && value !== '' && !(name === STATUS && value === '1'));
  const clear = () =>
    setAddress(
      (current) => {
        const next = new URLSearchParams(current);
        for (const name of [...next.keys()]) if (isFilterParam(name)) next.delete(name);
        return next;
      },
      { replace: true },
    );

  /** The file the server builds: of the page's filters and kind, or of the ticked rows; more than 10,000 rows is refused. */
  const exportXlsx = async (ids?: number[]) => {
    const query = new URLSearchParams({ format: 'xlsx' });
    if (ids) for (const id of ids) query.append('filter[ids][]', String(id));
    else {
      for (const [name, value] of address) if (isFilterParam(name) && value !== '') query.set(name, value);
      if (kind) query.set('filter[kind]', kind);
    }
    await api.download(`/api/v1/partners/export?${query}`);
  };
  const exportList = async () => {
    if (exporting) return;
    setExporting(true);
    try {
      await exportXlsx();
    } catch (error) {
      toast.show({ message: refusal(error) ?? t('partners.list.exportFailed'), tone: 'warning' });
    } finally {
      setExporting(false);
    }
  };
  const bulkActions: BulkAction<PartnerRow>[] = [{ key: 'export', run: (ids) => exportXlsx(ids) }];

  // The strip: the API's figures, each as of today (no comparison), amounts in the base currency named once.
  const stats = answer.meta?.stats;
  const unit = answer.meta?.currency_code;
  const places = (unit ? BASE_PLACES[unit] : undefined) ?? 4;
  const today = t('partners.list.asOfToday');
  const figures: StatFigure[] = stats
    ? [
        { key: 'active', label: t(`partners.list.activeCount.${word}`), value: String(stats.active_count.value) },
        ...(kind !== 'supplier' ? [{ key: 'receivables', label: t('partners.list.receivables'), value: formatMoney(String(stats.receivables_total.value), places), unit, note: today }] : []),
        ...(kind !== 'customer' ? [{ key: 'payables', label: t('partners.list.payables'), value: formatMoney(String(stats.payables_total.value), places), unit, note: today }] : []),
        ...(kind !== 'supplier'
          ? [
              {
                key: 'over',
                label: t('partners.list.overLimitCount'),
                value: String(stats.over_limit_count.value),
                note: today,
                onSelect: () =>
                  setAddress(
                    (current) => {
                      const next = new URLSearchParams(current);
                      next.set(OVER_LIMIT, '1');
                      return next;
                    },
                    { replace: true },
                  ),
              },
            ]
          : []),
      ]
    : [];
  const strip = showStats && (stats ? <StatsStrip label={t('partners.list.stats')} figures={figures} /> : answer.loading && <StatsStripSkeleton count={kind === 'supplier' ? 2 : kind === 'customer' ? 3 : 4} />);

  const title = t(`partners.list.title.${word}`);
  const newLabel = t(`partners.list.new.${word}`);
  const named = asking?.partner.name ?? '';
  // A balance that is not zero has a side (the API gives none at zero): the dialog adds V-27's line.
  const owes = asking ? asking.partner.receivable_side !== null || asking.partner.payable_side !== null : false;
  return (
    <ListPage
      header={
        <PageHeader
          title={title}
          mainAction={manage ? { label: newLabel, icon: RiAddLine, href: newHref } : undefined}
          actions={[{ label: t('partners.list.export'), icon: RiFileExcel2Line, onClick: () => void exportList(), disabled: exporting }]}
        />
      }
      toolbar={
        <>
          <FilterBar fields={fields} />
          {statsSwitch}
        </>
      }
      strip={strip}
      table={
        hasStatus && !staleLimit && (
          <>
            <DataTable<PartnerRow>
              // Keyed by kind: its columns and figures differ, and the hidden-columns choice is per list.
              key={word}
              caption={`partners.list.title.${word}`}
              columns={columns}
              source={{ queryKey: SOURCE_KEY, endpoint: '/api/v1/partners', params: { include: 'balance', ...(kind && { 'filter[kind]': kind }) } }}
              defaultSort='name'
              urlFilters
              bulkActions={bulkActions}
              rowHref={manage ? (partner) => `/partners/${partner.id}/edit` : undefined}
              onMeta={(meta, loading) => setAnswer({ meta: meta as (ReportMeta & PartnersMeta) | null, loading })}
              empty={{
                text: narrowed ? 'partners.list.noMatch' : `partners.list.empty.${word}`,
                action: narrowed ? (
                  <Button.Root variant='neutral' mode='stroke' size='small' onClick={clear}>
                    {t('filters.clear')}
                  </Button.Root>
                ) : (
                  manage && (
                    <Button.Root variant='primary' mode='filled' size='small' asChild>
                      <Link to={newHref}>
                        <Button.Icon as={RiAddLine} />
                        {newLabel}
                      </Link>
                    </Button.Root>
                  )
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
              title={t(asking?.action === 'delete' ? 'partners.list.deleteTitle' : 'partners.list.deactivateTitle', { name: named })}
              body={
                asking?.action === 'delete'
                  ? t('partners.list.deleteBody')
                  : `${t('partners.list.deactivateBody')}${owes ? ` ${t('partners.list.deactivateBalance')}` : ''}`
              }
              confirmLabel={t(asking?.action === 'delete' ? 'partners.list.delete' : 'partners.list.deactivate')}
              tone={asking?.action === 'delete' ? 'error' : 'neutral'}
              onConfirm={() => run(asking!.partner, asking!.action)}
              error={refusal(action.error)}
            />
          </>
        )
      }
    />
  );
}
