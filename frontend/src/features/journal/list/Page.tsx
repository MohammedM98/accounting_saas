import { RiAddLine, RiFileExcel2Line } from '@remixicon/react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useSearchParams } from 'react-router';
import { useShellDefaults } from '@/app/layout/AppShell';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { isFilterParam } from '@/components/shared/data-table/columns';
import { DataTable } from '@/components/shared/data-table/data-table';
import { FilterBar, type FilterField } from '@/components/shared/filter-bar';
import { ListPage } from '@/components/shared/layout/list-page';
import { PageHeader } from '@/components/shared/page-header';
import { StateBlock } from '@/components/shared/state-block';
import { toast } from '@/components/shared/toast';
import * as Button from '@/components/ui/button';
import { api, ApiError } from '@/lib/api';
import { useCan } from '@/lib/permissions';
import { useActiveBranches } from '@/features/branches/api';
import { useFiscalYears } from '@/features/fiscal-years/api';
import { journalEntriesQueryKey, useDeleteDraft, type JournalEntryRow } from './api';
import { ENTRY_TYPES, entryColumns } from './columns';

// S2-05 Journal entries list (docs/screens/S2.md), on ListPage like S1-08: PageHeader ("قيد جديد",
// "تصدير"), FilterBar (dates, status, type, branch, account, partner, search, all in the address) and DataTable
// (newest first, server sort and pages, the draft row's menu). The list opens on the shell's fiscal year
// and branch, written into the address once both are known; "مسح التصفية" goes back to them. A draft
// opens S2-06 for `journal.create`, anything else S2-07. The screen calculates nothing: every amount,
// date and count is the API's.

const SOURCE = { queryKey: journalEntriesQueryKey, endpoint: '/api/v1/journal-entries' };
const BRANCH = 'filter[branch_id]';
const FROM = 'filter[date_from]';
const TO = 'filter[date_to]';

/** The field's own message of a 422 (the export's row limit), else the server's message. */
function refusal(error: unknown): string | undefined {
  if (!(error instanceof ApiError) || error.status === 0) return undefined;
  // A failure that is not the API's JSON (a 502 page) has no message: the screen's own words then.
  return Object.values(error.errors)[0]?.[0] || error.message || undefined;
}

export function JournalListPage() {
  const { t } = useTranslation();
  const can = useCan();
  const navigate = useNavigate();
  const [address, setAddress] = useSearchParams();
  const shell = useShellDefaults();
  // The shell's own reads (cached): its defaults are final once both have answered.
  const branches = useActiveBranches();
  const years = useFiscalYears();
  const remove = useDeleteDraft();
  const [asking, setAsking] = useState<JournalEntryRow | null>(null);
  const [exporting, setExporting] = useState(false);

  const manage = can('journal.create');

  // The shell's year and branch, written into the address (the branch kept even as "الكل"), so the filters
  // show them and the address can be shared: when the list opens without them, and again whenever the top
  // bar's switch changes while the list is open (S1-06 part 2). Dates already in the address when it opens stay.
  const applied = address.has(BRANCH);
  const ready = !branches.isLoading && !years.isLoading;
  const shellKey = JSON.stringify([shell.filters[BRANCH] ?? '', shell.filters[FROM] ?? '', shell.filters[TO] ?? '']);
  const written = useRef<string | null>(null);
  useEffect(() => {
    if (!ready) return;
    const switched = written.current !== null && written.current !== shellKey;
    if (applied && !switched) {
      written.current = shellKey;
      return;
    }
    written.current = shellKey;
    setAddress(
      (current) => {
        const next = new URLSearchParams(current);
        next.set(BRANCH, shell.filters[BRANCH] ?? '');
        if (switched || (!next.has(FROM) && !next.has(TO))) {
          next.delete(FROM);
          next.delete(TO);
          if (shell.filters[FROM] && shell.filters[TO]) {
            next.set(FROM, shell.filters[FROM]);
            next.set(TO, shell.filters[TO]);
          }
        }
        return next;
      },
      { replace: true },
    );
  }, [applied, ready, shellKey, shell.filters, setAddress]);

  // `n` opens "قيد جديد" when the focus is not in a field, a dialog or a menu (part 7).
  useEffect(() => {
    if (!manage) return;
    const onKey = (event: KeyboardEvent) => {
      // The key itself, so the Arabic layout (ى) and Caps Lock open it too.
      if ((event.code !== 'KeyN' && event.key.toLowerCase() !== 'n') || event.ctrlKey || event.metaKey || event.altKey) return;
      if (event.target instanceof Element && event.target.closest('input, textarea, select, [contenteditable="true"], [role="dialog"], [role="alertdialog"], [role="menu"], [role="listbox"]')) return;
      event.preventDefault();
      void navigate('/journal-entries/new');
    };
    document.addEventListener('keydown', onKey);
    return () => document.removeEventListener('keydown', onKey);
  }, [manage, navigate]);

  const columns = entryColumns(
    manage
      ? {
          edit: (entry) => void navigate(`/journal-entries/${entry.id}/edit`),
          remove: (entry) => !remove.isPending && setAsking(entry),
        }
      : null,
  );

  const fields: FilterField[] = [
    { kind: 'search', label: 'journal.list.search' },
    { kind: 'dateRange', name: 'date', label: 'journal.list.date' },
    { kind: 'select', name: 'status', label: 'journal.list.status', options: (['draft', 'posted', 'reversed'] as const).map((state) => ({ value: state, label: `status.entry.${state}` })) },
    { kind: 'select', name: 'type', label: 'journal.list.type', options: ENTRY_TYPES.map((type) => ({ value: type, label: `journal.types.${type}` })) },
    { kind: 'select', name: 'branch_id', label: 'journal.list.branch', keepAll: true, options: (branches.data ?? []).map((branch) => ({ value: String(branch.id), text: branch.name })) },
    { kind: 'picker', name: 'account_id', label: 'journal.list.account', endpoint: '/api/v1/accounts', params: { 'filter[is_group]': '0' }, display: { code: 'code', name: 'name_ar' } },
    { kind: 'picker', name: 'partner_id', label: 'journal.list.partner', endpoint: '/api/v1/partners', display: { code: 'code', name: 'name' } },
  ];

  // A filter beyond the shell's defaults: only then can "مسح التصفية" show more.
  const narrowed = [...address].some(([name, value]) => isFilterParam(name) && value !== '' && (shell.filters[name] ?? '') !== value);

  // Back to the shell's defaults: the effect above writes them again.
  const clear = () =>
    setAddress(
      (current) => {
        const next = new URLSearchParams(current);
        for (const name of [...next.keys()]) if (isFilterParam(name)) next.delete(name);
        return next;
      },
      { replace: true },
    );

  // The filtered list as the server builds the file; more than 10,000 rows is refused (validation_failed).
  const exportXlsx = async () => {
    if (exporting) return;
    const query = new URLSearchParams({ format: 'xlsx' });
    for (const [name, value] of address) if (isFilterParam(name) && value !== '') query.set(name, value);
    setExporting(true);
    try {
      await api.download(`/api/v1/journal-entries/export?${query}`);
    } catch (error) {
      toast.show({ message: refusal(error) ?? t('journal.list.exportFailed'), tone: 'warning' });
    } finally {
      setExporting(false);
    }
  };

  const newEntry = manage ? { label: t('journal.list.new'), icon: RiAddLine, href: '/journal-entries/new' } : undefined;

  return (
    <ListPage
      header={
        <PageHeader
          title={t('journal.list.title')}
          mainAction={newEntry}
          actions={[{ label: t('journal.list.export'), icon: RiFileExcel2Line, onClick: () => void exportXlsx(), disabled: exporting }]}
        />
      }
      toolbar={<FilterBar fields={fields} />}
      table={
        <>
          {!applied ? (
            <StateBlock state='loading' shape='list' />
          ) : (
            <DataTable<JournalEntryRow>
              caption='journal.list.caption'
              columns={columns}
              source={SOURCE}
              defaultSort='-entry_date'
              urlFilters
              // A draft opens its form for whoever may change it; a booked entry always its view.
              rowHref={(entry) => (entry.status === 'draft' && manage ? `/journal-entries/${entry.id}/edit` : `/journal-entries/${entry.id}`)}
              empty={{
                text: 'journal.list.empty',
                action: (
                  <div className='flex flex-wrap items-center justify-center gap-2'>
                    {newEntry && (
                      <Button.Root variant='primary' mode='filled' size='small' asChild>
                        <Link to={newEntry.href}>
                          <Button.Icon as={RiAddLine} />
                          {newEntry.label}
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
            open={asking !== null}
            onOpenChange={(open) => {
              if (open) return;
              setAsking(null);
              remove.reset();
            }}
            title={t('journal.list.deleteTitle')}
            body={t('journal.list.deleteBody', { description: asking?.description ?? '' })}
            confirmLabel={t('journal.list.delete')}
            tone='error'
            onConfirm={async () => {
              await remove.mutateAsync(asking!);
              toast.show({ message: t('journal.list.deleted') });
            }}
            error={refusal(remove.error)}
          />
        </>
      }
    />
  );
}
