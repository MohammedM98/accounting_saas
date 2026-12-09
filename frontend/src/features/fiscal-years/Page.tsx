import { RiAddLine, RiArrowLeftSLine } from '@remixicon/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useLocation, useNavigate, useParams } from 'react-router';
import type { Column } from '@/components/shared/data-table/data-table';
import { DataTable } from '@/components/shared/data-table/data-table';
import { FilterBar } from '@/components/shared/filter-bar';
import { usePhone } from '@/components/shared/layout/form-page';
import { ListPage } from '@/components/shared/layout/list-page';
import { PageHeader } from '@/components/shared/page-header';
import * as Button from '@/components/ui/button';
import * as LinkButton from '@/components/ui/link-button';
import { useCan } from '@/lib/permissions';
import { fiscalYearsQueryKey, useFiscalYears, type FiscalYear } from './api';
import { PeriodsPane } from './PeriodsPane';
import { YearDialog } from './YearDialog';

// S2-04 Fiscal years and periods (docs/screens/S2.md) on ListPage with two panes: the years, newest
// first and filtered by status, then the chosen year's periods (PeriodsPane). The choice is the address,
// `/fiscal-years/:id`, as S2-03's: a row, or Up and Down, choose in place on a wide screen; on a phone the
// row opens the periods as their own page. A new company sees the empty state with "سنة مالية جديدة"
// (F2), and the link to the next step, the users, sits under the list. A read-only company sees both
// panes with no button.

const SOURCE = {
  queryKey: fiscalYearsQueryKey,
  endpoint: '/api/v1/fiscal-years',
};

const COLUMNS: Column<FiscalYear>[] = [
  { key: 'name', header: 'fiscalYears.list.name', type: 'code', width: 'sm' },
  {
    key: 'start_date',
    header: 'fiscalYears.list.start',
    type: 'date',
    sortable: true,
  },
  { key: 'end_date', header: 'fiscalYears.list.end', type: 'date' },
  {
    key: 'status',
    header: 'fiscalYears.list.status',
    type: 'status',
    status: 'year',
  },
  { key: 'closed_at', header: 'fiscalYears.list.closedAt', type: 'moment' },
  // S2-07 is PK-05's; the link is there for the closed years it makes.
  {
    key: 'closing_entry.number',
    header: 'fiscalYears.list.closingEntry',
    type: 'code',
    href: (year) => (year.closing_entry ? `/journal-entries/${year.closing_entry.id}` : undefined),
  },
];

export function FiscalYearsPage() {
  const { t } = useTranslation();
  const can = useCan();
  const phone = usePhone();
  const navigate = useNavigate();
  const { search } = useLocation();
  const { id } = useParams();
  const years = useFiscalYears();
  const [creating, setCreating] = useState(false);
  const manage = can('periods.manage');
  const chosen = years.data?.data.find((year) => String(year.id) === id);
  const none = years.data?.data.length === 0;

  const choose = (year: FiscalYear) =>
    void navigate(`/fiscal-years/${year.id}${search}`, {
      replace: !phone,
      state: phone ? { fromList: true } : undefined,
    });

  return (
    <>
      <ListPage
        header={
          <PageHeader
            title={t('fiscalYears.list.title')}
            mainAction={
              manage
                ? {
                    label: t('fiscalYears.list.new'),
                    icon: RiAddLine,
                    onClick: () => setCreating(true),
                    // The dialog opens on the server's proposal (meta.next_year), so not before the list answers.
                    disabled: !years.data,
                  }
                : undefined
            }
          />
        }
        toolbar={
          !none && (
            <FilterBar
              fields={[
                {
                  kind: 'select',
                  name: 'status',
                  label: 'fiscalYears.list.status',
                  options: [
                    { value: 'open', label: 'status.year.open' },
                    { value: 'closed', label: 'status.year.closed' },
                  ],
                },
              ]}
            />
          )
        }
        table={
          <div className='flex flex-col gap-4'>
            <DataTable<FiscalYear>
              caption='fiscalYears.list.caption'
              columns={COLUMNS}
              source={SOURCE}
              defaultSort='-start_date'
              urlFilters
              selected={id ?? null}
              onRowOpen={choose}
              empty={
                none
                  ? {
                      text: 'fiscalYears.list.empty',
                      action: manage && (
                        <Button.Root variant='neutral' mode='stroke' size='small' onClick={() => setCreating(true)}>
                          <Button.Icon as={RiAddLine} />
                          {t('fiscalYears.list.new')}
                        </Button.Root>
                      ),
                    }
                  : { text: 'fiscalYears.list.emptyFiltered' }
              }
            />
            {can('users.manage') && (
              <LinkButton.Root variant='primary' size='medium' asChild className='self-start'>
                <Link to='/users'>
                  {t('fiscalYears.list.next')}
                  {/* Forward in a right-to-left page. */}
                  <LinkButton.Icon as={RiArrowLeftSLine} aria-hidden />
                </Link>
              </LinkButton.Root>
            )}
          </div>
        }
        side={
          none ? undefined : (
            <PeriodsPane
              year={chosen}
              loading={id !== undefined && years.isPending}
              failed={
                id !== undefined && years.isError
                  ? {
                      retry: () => void years.refetch(),
                      retrying: years.isFetching,
                    }
                  : undefined
              }
              manage={manage}
              lock={can('periods.lock')}
            />
          )
        }
        phonePane={id === undefined ? 'table' : 'side'}
      />
      {/* Outside the list, which moves when the first year brings the end pane. */}
      {creating && years.data && <YearDialog next={years.data.meta.next_year} onCreated={choose} onClose={() => setCreating(false)} />}
    </>
  );
}
