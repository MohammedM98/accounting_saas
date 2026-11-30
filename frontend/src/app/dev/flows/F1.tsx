import { useTranslation } from 'react-i18next';
import { AuthPage } from '@/components/shared/layout/auth-page';
import { DashboardPage } from '@/components/shared/layout/dashboard-page';
import { StatsStrip, type StatFigure } from '@/components/shared/layout/stats-strip';
import { StateBlock } from '@/components/shared/state-block';
import * as LinkButton from '@/components/ui/link-button';
import { formatMoney } from '@/lib/money';
import { dashboardStats } from '@/test/mocks/foundations';
import { DevHeader } from '../foundations/frame';
import { TextField } from '../foundations/parts';
import { NextButton, type FlowStep, type StepProps } from './flow';

// F1 Sign in (plan B11): login (S1-01), the two-factor code (S1-05), then the dashboard (S4-01).

function Login({ to }: StepProps) {
  const { t } = useTranslation();
  const a = (key: string) => t(`dev.flows.f1.${key}`);
  return (
    <AuthPage
      title={a('loginTitle')}
      footer={
        <LinkButton.Root variant='primary' size='medium'>
          {a('forgot')}
        </LinkButton.Root>
      }
    >
      <div className='flex flex-col gap-4'>
        <TextField id='flow-login-email' label={a('email')} type='email' ltr defaultValue='salma.khatib@alrayan.ps' />
        <TextField id='flow-login-password' label={a('password')} type='password' ltr defaultValue='password-1' />
        <NextButton to={to('two-factor')} size='medium' className='w-full'>
          {a('signIn')}
        </NextButton>
      </div>
    </AuthPage>
  );
}

function TwoFactor({ to }: StepProps) {
  const { t } = useTranslation();
  const a = (key: string) => t(`dev.flows.f1.${key}`);
  return (
    <AuthPage title={a('codeTitle')} line={a('codeLine')}>
      <div className='flex flex-col gap-4'>
        <TextField id='flow-2fa-code' label={a('code')} ltr defaultValue='482913' hint={a('codeHint')} />
        <NextButton to={to('dashboard')} size='medium' className='w-full'>
          {a('verify')}
        </NextButton>
      </div>
    </AuthPage>
  );
}

function Dashboard() {
  const { t } = useTranslation();
  const d = (key: string) => t(`dev.foundations.dashboard.${key}`);
  const unit = t('dev.flows.doc.unit');
  const s = dashboardStats;
  const figures: StatFigure[] = [
    { key: 'cash', label: d('cash'), value: formatMoney(s.cash.value, 2), unit, comparison: { change: s.cash.change, tone: 'good' } },
    { key: 'receivables', label: d('receivables'), value: formatMoney(s.receivables.value, 2), unit, comparison: { change: s.receivables.change, tone: 'neutral' } },
    { key: 'payables', label: d('payables'), value: formatMoney(s.payables.value, 2), unit, comparison: { change: s.payables.change, tone: 'neutral' } },
    { key: 'profit', label: d('profit'), value: formatMoney(s.profit.value, 2), unit, comparison: { change: s.profit.change, tone: 'neutral' } },
  ];
  return (
    <DashboardPage
      header={<DevHeader title={d('title')} line={d('line')} />}
      strip={<StatsStrip label={d('stats')} figures={figures} />}
      widgets={(['revenue', 'cashLine', 'expenses', 'actions'] as const).map((key) => ({
        key,
        title: d(`widgets.${key}`),
        children: <StateBlock state='empty' text={d('widgetPending')} />,
      }))}
    />
  );
}

export const f1: FlowStep[] = [
  { slug: 'login', code: 'S1-01', Page: Login, plain: true },
  { slug: 'two-factor', code: 'S1-05', Page: TwoFactor, plain: true },
  { slug: 'dashboard', code: 'S4-01', Page: Dashboard },
];
