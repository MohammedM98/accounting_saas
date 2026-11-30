import { RiRefreshLine } from '@remixicon/react';
import { useTranslation } from 'react-i18next';
import { DashboardPage, type DashboardWidget } from '@/components/shared/layout/dashboard-page';
import { StatsStrip, StatsStripSkeleton, type StatFigure } from '@/components/shared/layout/stats-strip';
import { StateBlock } from '@/components/shared/state-block';
import * as Button from '@/components/ui/button';
import * as Label from '@/components/ui/label';
import * as Select from '@/components/ui/select';
import { formatMoney } from '@/lib/money';
import { dashboardStats, filterLists } from '@/test/mocks/foundations';
import { DevFrame, DevHeader, useDevState } from './frame';

// `/dev/foundations/dashboard` (PK-00-P4-09): DashboardPage with the figures strip of S4-01 and the
// five widget places, empty: PK-09 builds the widgets (`components/shared/widgets/`) into them.

const STATES = ['data', 'loading', 'error'] as const;
const WIDGETS = ['revenue', 'cashLine', 'expenses', 'actions', 'cheques'] as const;

export function DashboardFoundation() {
  const { t } = useTranslation();
  const [state, picker] = useDevState(STATES);
  const d = (key: string) => t(`dev.foundations.dashboard.${key}`);
  const unit = t('dev.foundations.list.unit');

  const s = dashboardStats;
  const figures: StatFigure[] = [
    { key: 'cash', label: d('cash'), value: formatMoney(s.cash.value, 2), unit, comparison: { change: s.cash.change, tone: 'good' } },
    { key: 'receivables', label: d('receivables'), value: formatMoney(s.receivables.value, 2), unit, comparison: { change: s.receivables.change, tone: 'neutral' } },
    { key: 'payables', label: d('payables'), value: formatMoney(s.payables.value, 2), unit, comparison: { change: s.payables.change, tone: 'neutral' } },
    { key: 'profit', label: d('profit'), value: formatMoney(s.profit.value, 2), unit, comparison: { change: s.profit.change, tone: 'neutral' } },
  ];

  const widgets: DashboardWidget[] = WIDGETS.map((key) => ({
    key,
    title: d(`widgets.${key}`),
    children:
      state === 'loading' ? (
        <StateBlock state='loading' shape='cards' />
      ) : state === 'error' ? (
        <StateBlock state='error' message={t('dev.foundations.list.error')} onRetry={() => {}} />
      ) : (
        <StateBlock state='empty' text={d('widgetPending')} />
      ),
  }));

  return (
    <DevFrame>
      {picker}
      <DashboardPage
        header={
          <DevHeader
            title={d('title')}
            line={d('line')}
            actions={
              <Button.Root variant='neutral' mode='stroke' size='xsmall'>
                <Button.Icon as={RiRefreshLine} />
                {d('refresh')}
              </Button.Root>
            }
          />
        }
        filters={
          <>
            <div className='flex flex-col gap-1'>
              <Label.Root htmlFor='dev-dashboard-range'>{t('dev.foundations.report.quick')}</Label.Root>
              <Select.Root defaultValue='year' size='small'>
                <Select.Trigger id='dev-dashboard-range' className='w-44'>
                  <Select.Value />
                </Select.Trigger>
                <Select.Content>
                  {(['thisMonth', 'thisPeriod', 'thisYear'] as const).map((key) => (
                    <Select.Item key={key} value={key === 'thisYear' ? 'year' : key}>
                      {t(`dev.foundations.report.${key}`)}
                    </Select.Item>
                  ))}
                </Select.Content>
              </Select.Root>
            </div>
            <div className='flex flex-col gap-1'>
              <Label.Root htmlFor='dev-dashboard-branch'>{t('dev.foundations.report.branch')}</Label.Root>
              <Select.Root defaultValue='all' size='small'>
                <Select.Trigger id='dev-dashboard-branch' className='w-36'>
                  <Select.Value />
                </Select.Trigger>
                <Select.Content>
                  <Select.Item value='all'>{t('dev.foundations.report.allBranches')}</Select.Item>
                  {filterLists.branches.map((branch) => (
                    <Select.Item key={branch.id} value={String(branch.id)}>
                      {branch.name}
                    </Select.Item>
                  ))}
                </Select.Content>
              </Select.Root>
            </div>
          </>
        }
        strip={state === 'loading' ? <StatsStripSkeleton /> : state === 'data' && <StatsStrip label={d('stats')} figures={figures} />}
        widgets={widgets}
      />
    </DevFrame>
  );
}
