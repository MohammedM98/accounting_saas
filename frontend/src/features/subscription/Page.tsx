import { RiErrorWarningLine } from '@remixicon/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { WholeTable } from '@/components/shared/data-table/whole-table';
import { Widget } from '@/components/shared/layout/dashboard-page';
import { InfoGrid, type InfoItem } from '@/components/shared/layout/document-view-page';
import { BottomDock, HeaderRow, usePhone } from '@/components/shared/layout/form-page';
import { PageHeader } from '@/components/shared/page-header';
import { StateBlock } from '@/components/shared/state-block';
import { StatusBadge } from '@/components/shared/status-badge';
import { UsageMeter } from '@/components/shared/widgets/UsageMeter';
import * as Alert from '@/components/ui/alert';
import * as Badge from '@/components/ui/badge';
import * as Button from '@/components/ui/button';
import * as LinkButton from '@/components/ui/link-button';
import { formatMoment } from '@/lib/date';
import { useMe } from '@/lib/permissions';
import { formatMoney } from '@/lib/money';
import { useSubscription, type BillingCycle, type SubscriptionPage as Answer } from './api';
import { RenewalDialog } from './RenewalDialog';

// S5-01 Subscription (docs/screens/S5.md): the current subscription with its state and the end that
// applies, the usage against the plan's limits, the active plans, the history and the platform's
// contact, with "طلب تجديد أو تغيير الباقة". Every number is the API's (days left, counts); the page
// only formats. It stays open, and its request works, while the company is read-only (V-33). The plans
// and the history come whole in the page's one answer, so they are drawn by WholeTable, not DataTable,
// which reads its own endpoint page by page.

// The billing currency is USD, with two places (Q-10-02): a plan's price is shown in them.
const PRICE_PLACES = 2;

// The page's column, as the foundations lay theirs out.
const column = 'flex flex-1 flex-col gap-4';

/** A UTC moment from the API as its date, the way S1-14 says when the subscription ended. */
const day = (moment: string | null) => (moment ? formatMoment(moment).slice(0, 10) : null);

/** An end still ahead as the last day it covers: the end is the midnight after it (decision 109). */
const lastDay = (moment: string | null) => (moment ? day(new Date(Date.parse(moment) - 1000).toISOString()) : null);

function Current({ current, cycle }: { current: NonNullable<Answer['current']>; cycle: (c: BillingCycle | null) => string }) {
  const { t } = useTranslation();
  // The server's word, which also counts an end passed before the hourly job marks it (V-33).
  const readOnly = useMe().data?.read_only ?? false;
  const suspended = current.status === 'suspended';
  const trial = current.status === 'trial';
  // A company that never paid ended with its trial.
  const ended = current.current_period_ends_at ?? current.trial_ends_at;
  // The end that applies: the trial's, else the paid period's (part 1.2).
  const end = suspended ? day(current.suspended_at) : readOnly ? day(ended) : lastDay(trial ? current.trial_ends_at : current.current_period_ends_at);
  const left = trial ? current.trial_days_left : current.days_left;
  const items: InfoItem[] = [
    {
      key: 'plan',
      label: t('subscription.current.plan'),
      value: (
        <span className='flex flex-wrap items-center gap-2'>
          {current.plan.name_ar}
          <StatusBadge kind='subscription' state={current.status} />
        </span>
      ),
    },
    { key: 'cycle', label: t('subscription.current.cycle'), value: cycle(current.billing_cycle) },
    { key: 'start', label: t('subscription.current.start'), value: day(current.starts_at) },
    ...(end
      ? [
          {
            key: 'end',
            wide: true,
            label: t('subscription.current.end'),
            value: (
              <span className='flex flex-wrap gap-x-3'>
                <span>{t(`subscription.current.${suspended ? 'suspended' : readOnly ? 'ended' : trial ? 'trialEnds' : 'periodEnds'}`, { date: end })}</span>
                {!readOnly && left !== null && <span>{t('subscription.current.left', { count: left })}</span>}
              </span>
            ),
          },
        ]
      : []),
  ];
  return (
    <Widget title={t('subscription.current.title')}>
      {readOnly && (
        <Alert.Root variant='lighter' status='error' size='small'>
          <Alert.Icon as={RiErrorWarningLine} />
          {t('subscription.current.readOnly')}
        </Alert.Root>
      )}
      <InfoGrid items={items} />
    </Widget>
  );
}

function Contact({ contact }: { contact: Answer['contact'] }) {
  const { t } = useTranslation();
  const link = (href: string, text: string) => (
    <LinkButton.Root asChild variant='primary' size='medium' underline>
      <a dir='ltr' href={href}>
        {text}
      </a>
    </LinkButton.Root>
  );
  // Each part shows only when the platform has it (PK-10 owner point 9).
  const items: InfoItem[] = [
    ...(contact.email ? [{ key: 'email', label: t('subscription.contact.email'), value: link(`mailto:${contact.email}`, contact.email) }] : []),
    ...(contact.phone ? [{ key: 'phone', label: t('subscription.contact.phone'), value: link(`tel:${contact.phone}`, contact.phone) }] : []),
    ...(contact.payment_instructions ? [{ key: 'pay', label: t('subscription.contact.payment'), value: contact.payment_instructions, wide: true }] : []),
  ];
  if (items.length === 0) return null;
  return (
    <Widget title={t('subscription.contact.title')}>
      <InfoGrid items={items} />
    </Widget>
  );
}

export function SubscriptionPage() {
  const { t } = useTranslation();
  const phone = usePhone();
  const page = useSubscription();
  const [asking, setAsking] = useState(false);
  const data = page.data;
  const cycle = (c: BillingCycle | null) => (c ? t(`subscription.cycle.${c}`) : '—');
  const limit = (n: number | null) => (n === null ? t('widgets.usage.unlimited') : String(n));
  const currency = data?.plans[0]?.currency_code ?? data?.current?.plan.currency_code ?? '';

  const request = data && (
    <Button.Root variant='primary' mode='filled' size='small' onClick={() => setAsking(true)}>
      {t('subscription.request.title')}
    </Button.Root>
  );

  return (
    <div className={column}>
      <HeaderRow header={<PageHeader title={t('subscription.title')} />} main={request} phone={phone} />
      {page.error && !data ? (
        <StateBlock state='error' message={t('subscription.error')} onRetry={() => void page.refetch()} retrying={page.isFetching} />
      ) : !data ? (
        <StateBlock state='loading' shape='document' />
      ) : (
        <>
          <div className='grid items-start gap-4 lg:grid-cols-2'>
            {data.current && <Current current={data.current} cycle={cycle} />}
            <Widget title={t('subscription.usage.title')}>
              <UsageMeter label={t('subscription.usage.users')} used={data.usage.users_count} limit={data.current?.plan.max_users ?? null} />
              <UsageMeter label={t('subscription.usage.branches')} used={data.usage.branches_count} limit={data.current?.plan.max_branches ?? null} />
            </Widget>
          </div>
          <Widget title={t('subscription.plans.title')}>
            <WholeTable
              label={t('subscription.plans.title')}
              rows={data.plans}
              empty='—'
              columns={[
                {
                  key: 'name',
                  header: t('subscription.plans.name'),
                  cell: (p) => (
                    <span className='flex flex-wrap items-center gap-2'>
                      {p.name_ar}
                      {p.id === data.current?.plan.id && (
                        <Badge.Root variant='lighter' size='small' color='blue'>
                          {t('subscription.plans.yours')}
                        </Badge.Root>
                      )}
                    </span>
                  ),
                },
                { key: 'monthly', header: t('subscription.plans.monthly', { currency }), cell: (p) => formatMoney(p.price_monthly, PRICE_PLACES), numeric: true },
                { key: 'yearly', header: t('subscription.plans.yearly', { currency }), cell: (p) => formatMoney(p.price_yearly, PRICE_PLACES), numeric: true },
                { key: 'users', header: t('subscription.plans.users'), cell: (p) => limit(p.max_users), numeric: true },
                { key: 'branches', header: t('subscription.plans.branches'), cell: (p) => limit(p.max_branches), numeric: true },
                { key: 'trial', header: t('subscription.plans.trialDays'), cell: (p) => p.trial_days, numeric: true },
              ]}
            />
          </Widget>
          <Widget title={t('subscription.history.title')}>
            <WholeTable
              label={t('subscription.history.title')}
              rows={data.history}
              empty={t('subscription.history.empty')}
              columns={[
                { key: 'plan', header: t('subscription.history.plan'), cell: (h) => h.plan.name_ar },
                { key: 'status', header: t('subscription.history.status'), cell: (h) => <StatusBadge kind='subscription' state={h.status} /> },
                { key: 'cycle', header: t('subscription.current.cycle'), cell: (h) => cycle(h.billing_cycle) },
                { key: 'start', header: t('subscription.current.start'), cell: (h) => day(h.starts_at), numeric: true },
                { key: 'end', header: t('subscription.history.end'), cell: (h) => day(h.current_period_ends_at ?? h.trial_ends_at) ?? '—', numeric: true },
              ]}
            />
          </Widget>
          <Contact contact={data.contact} />
        </>
      )}
      {phone && <BottomDock main={request} />}
      {asking && data && <RenewalDialog plans={data.plans} current={data.current} onClose={() => setAsking(false)} />}
    </div>
  );
}
