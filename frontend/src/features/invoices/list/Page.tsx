import { RiAddLine, RiFileExcel2Line } from '@remixicon/react';
import { useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useSearchParams } from 'react-router';
import { useNewKey, useShellFilters } from '@/app/layout/list-page';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { BASE_PLACES, isFilterParam } from '@/components/shared/data-table/columns';
import { DataTable, type ReportMeta } from '@/components/shared/data-table/data-table';
import { rowOrFirst } from '@/components/shared/data-table/row-focus';
import { FilterBar, type FilterField } from '@/components/shared/filter-bar';
import { ListPage } from '@/components/shared/layout/list-page';
import { growth, StatsStrip, StatsStripSkeleton, useStatsSwitch, type StatFigure } from '@/components/shared/layout/stats-strip';
import { PageHeader } from '@/components/shared/page-header';
import { StateBlock } from '@/components/shared/state-block';
import { toast } from '@/components/shared/toast';
import * as Button from '@/components/ui/button';
import { api, refusal } from '@/lib/api';
import { formatMoney } from '@/lib/money';
import { useCan } from '@/lib/permissions';
import { FailureAlert } from '@/features/auth/failure';
import { useActiveBranches } from '@/features/branches/api';
import { useActiveCurrencies } from '@/features/currencies/api';
import { invoicesQueryKey, useDeleteInvoice, type InvoiceRow, type SalesMeta } from './api';
import { invoiceBulkActions } from './bulk';
import { salesColumns } from './columns';

// S3-05 Sales invoices list (docs/screens/S3.md), on ListPage like S2-05: PageHeader ("فاتورة مبيعات
// جديدة", "تصدير"), FilterBar (all in the address, opening on the shell's year and branch), the switch
// "عرض الإحصاءات", the strip from `meta.stats`, and DataTable (newest first, the row menu by state, the bulk
// bar). A draft opens S3-06 for `invoices.create`, anything else S3-09. The screen calculates nothing:
// every amount, comparison, "متأخرة" and total is the API's.

const SOURCE = { queryKey: invoicesQueryKey, endpoint: '/api/v1/invoices', params: { 'filter[type]': 'sales' } };
const NEW = '/sales-invoices/new';
const STATES = ['draft', 'approved', 'partially_paid', 'paid', 'cancelled'] as const;

export function SalesInvoicesPage() {
  const { t } = useTranslation();
  const can = useCan();
  const navigate = useNavigate();
  const [address, setAddress] = useSearchParams();
  const { applied, narrowed, beyondRange, clear } = useShellFilters();
  const branches = useActiveBranches();
  const currencies = useActiveCurrencies();
  const remove = useDeleteInvoice();
  // The question stays while its dialog closes, so the closing dialog keeps its words and the focus its row.
  const [asking, setAsking] = useState<{ invoice: InvoiceRow; open: boolean } | null>(null);
  const [exporting, setExporting] = useState(false);
  const printing = useRef(false);
  const [answer, setAnswer] = useState<{ meta: (ReportMeta & SalesMeta) | null; loading: boolean }>({ meta: null, loading: true });
  const [refused, setRefused] = useState<Record<string, string[]> | null>(null);
  const [showStats, statsSwitch] = useStatsSwitch('sales-invoices');

  const manage = can('invoices.create');
  useNewKey(manage ? NEW : undefined);

  const print = async (invoice: InvoiceRow) => {
    if (printing.current) return;
    printing.current = true;
    // The server takes a moment to build the PDF, and the menu that asked is closed.
    toast.show({ message: t('invoices.list.printing', { number: invoice.number }), tone: 'information' });
    try {
      await api.print(`/api/v1/invoices/${invoice.id}/export?format=pdf`);
    } catch (error) {
      toast.show({ message: refusal(error) ?? t('invoices.list.printFailed'), tone: 'warning' });
    } finally {
      printing.current = false;
    }
  };

  const columns = salesColumns({
    print: (invoice) => void print(invoice),
    ...(manage && {
      edit: (invoice) => void navigate(`/sales-invoices/${invoice.id}/edit`),
      remove: (invoice) => !remove.isPending && setAsking({ invoice, open: true }),
      giveBack: (invoice) => void navigate(`/returns/new?invoice_id=${invoice.id}`),
    }),
  });

  // A refused range is said beside its dates; another refused filter (an old link) above the toolbar.
  const rangeError = refused?.['filter.date_to']?.[0] ?? refused?.['filter.date_from']?.[0];
  const otherError = refused && !rangeError ? Object.values(refused)[0]?.[0] : undefined;

  const fields: FilterField[] = [
    { kind: 'search', label: 'invoices.list.search' },
    { kind: 'dateRange', name: 'date', label: 'invoices.list.date', error: rangeError },
    { kind: 'select', name: 'status', label: 'invoices.list.status', options: STATES.map((state) => ({ value: state, label: `status.invoice.${state}` })) },
    { kind: 'picker', name: 'partner_id', label: 'invoices.list.customer', endpoint: '/api/v1/partners', params: { 'filter[kind]': 'customer' }, display: { code: 'code', name: 'name' } },
    { kind: 'select', name: 'branch_id', label: 'invoices.list.branch', keepAll: true, options: (branches.data ?? []).map((branch) => ({ value: String(branch.id), text: branch.name })) },
    { kind: 'select', name: 'currency_id', label: 'invoices.list.currency', options: (currencies.data ?? []).map((currency) => ({ value: String(currency.id), text: currency.code })) },
    { kind: 'toggle', name: 'overdue', label: 'invoices.list.overdueOnly' },
  ];

  // The filtered list as the server builds the file; more than 10,000 rows is refused (validation_failed).
  const exportXlsx = async () => {
    if (exporting) return;
    const query = new URLSearchParams({ format: 'xlsx', ...SOURCE.params });
    for (const [name, value] of address) if (isFilterParam(name) && value !== '') query.set(name, value);
    setExporting(true);
    try {
      await api.download(`/api/v1/invoices/export?${query}`);
    } catch (error) {
      toast.show({ message: refusal(error) ?? t('invoices.list.exportFailed'), tone: 'warning' });
    } finally {
      setExporting(false);
    }
  };

  // The strip: the API's figures, amounts in the base currency; the overdue one is of today, its count in the note.
  const stats = answer.meta?.stats;
  const unit = answer.meta?.currency_code;
  const amount = (value: string | number) => formatMoney(String(value), (unit ? BASE_PLACES[unit] : undefined) ?? 4);
  const figures: StatFigure[] = stats
    ? [
        { key: 'count', label: t('invoices.list.count'), value: String(stats.count.value), comparison: growth(stats.count) },
        { key: 'invoiced', label: t('invoices.list.invoiced'), value: amount(stats.invoiced.value), unit, comparison: growth(stats.invoiced) },
        { key: 'collected', label: t('invoices.list.collected'), value: amount(stats.collected.value), unit, comparison: growth(stats.collected) },
        {
          key: 'overdue',
          label: t('invoices.list.overdue'),
          value: amount(stats.overdue.value),
          unit,
          note: t('invoices.list.overdueNote', { count: Number(stats.overdue_count.value) }),
          onSelect: () =>
            setAddress(
              (current) => {
                const next = new URLSearchParams(current);
                next.set('filter[overdue]', '1');
                return next;
              },
              { replace: true },
            ),
        },
      ]
    : [];
  const strip = showStats && (stats ? <StatsStrip label={t('invoices.list.stats')} figures={figures} /> : (!applied || answer.loading) && <StatsStripSkeleton count={4} />);

  const newLabel = t('invoices.list.new');
  return (
    <ListPage
      header={
        <PageHeader
          title={t('invoices.list.title')}
          mainAction={manage ? { label: newLabel, icon: RiAddLine, href: NEW } : undefined}
          actions={[{ label: t('invoices.list.export'), icon: RiFileExcel2Line, onClick: () => void exportXlsx(), disabled: exporting }]}
        />
      }
      message={otherError && <FailureAlert error={null}>{otherError}</FailureAlert>}
      toolbar={
        <>
          <FilterBar fields={fields} />
          {statsSwitch}
        </>
      }
      strip={strip}
      table={
        <>
          {!applied ? (
            <StateBlock state='loading' shape='list' />
          ) : (
            <DataTable<InvoiceRow>
              caption='invoices.list.title'
              columns={columns}
              source={SOURCE}
              defaultSort='-invoice_date'
              urlFilters
              bulkActions={invoiceBulkActions('sales', manage, t('table.bulk.failed'))}
              onFilterRefused={setRefused}
              onMeta={(meta, loading) => setAnswer({ meta: meta as (ReportMeta & SalesMeta) | null, loading })}
              // A draft opens its form for whoever may change it; an approved invoice always its view.
              rowHref={(invoice) => (invoice.status === 'draft' && manage ? `/sales-invoices/${invoice.id}/edit` : `/invoices/${invoice.id}`)}
              empty={{
                text: beyondRange ? 'invoices.list.noMatch' : 'invoices.list.empty',
                action: (
                  <div className='flex flex-wrap items-center justify-center gap-2'>
                    {manage && !beyondRange && (
                      <Button.Root variant='primary' mode='filled' size='small' asChild>
                        <Link to={NEW}>
                          <Button.Icon as={RiAddLine} />
                          {newLabel}
                        </Link>
                      </Button.Root>
                    )}
                    {narrowed && (
                      <Button.Root variant='neutral' mode='stroke' size='small' onClick={clear}>
                        {t('filters.clear')}
                      </Button.Root>
                    )}
                  </div>
                ),
              }}
            />
          )}
          <ConfirmDialog
            open={asking?.open === true}
            onOpenChange={(open) => {
              if (open) return;
              setAsking((question) => question && { ...question, open: false });
              remove.reset();
            }}
            title={t('invoices.list.deleteTitle')}
            body={t('invoices.list.deleteBody', { customer: asking?.invoice.partner.name ?? '' })}
            confirmLabel={t('invoices.list.delete')}
            tone='error'
            onConfirm={async () => {
              await remove.mutateAsync(asking!.invoice);
              toast.show({ message: t('invoices.list.deleted') });
            }}
            error={refusal(remove.error)}
            returnFocus={() => rowOrFirst(t('invoices.list.title'), asking?.invoice.id)}
          />
        </>
      }
    />
  );
}
