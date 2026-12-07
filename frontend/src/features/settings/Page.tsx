import { RiArrowLeftSLine } from '@remixicon/react';
import { useTranslation } from 'react-i18next';
import { Link, Navigate, useLocation, useNavigate, useParams } from 'react-router';
import { PageHeader } from '@/components/shared/page-header';
import { SettingsPage } from '@/components/shared/layout/settings-page';
import { StateBlock } from '@/components/shared/state-block';
import * as LinkButton from '@/components/ui/link-button';
import { useCan, useMe } from '@/lib/permissions';
import { useSettings } from './api';
import { CompanyTab, type TabParts } from './CompanyTab';
import { DefaultsTab } from './DefaultsTab';
import { NumberingTab } from './NumberingTab';

// S1-12 Company settings (docs/screens/S1.md) on SettingsPage: "إعدادات الشركة" and its three tabs, each
// its own route (`/settings/company`, `/settings/numbering`, `/settings/defaults`). `settings.manage`
// only; the route's guard shows the 403 page to anyone else. F2's second step, straight after S1-02:
// every tab ends with the link to the next, the chart of accounts (S2-01).

const TABS = ['company', 'numbering', 'defaults'] as const;
type Tab = (typeof TABS)[number];

export function SettingsScreen() {
  const { tab } = useParams();
  const open = TABS.find((key) => key === tab);
  if (!open) return <Navigate to='/settings/company' replace />;
  return <Settings tab={open} />;
}

// One page for every tab. Each tab is its own component around the page, so a tab change draws the
// page again; the chosen tab takes the focus back (`focusTab`).
function Settings({ tab }: { tab: Tab }) {
  const { t } = useTranslation();
  const navigate = useNavigate();
  // Each tab is its own component, so a new tab draws the page again: its tab takes the focus back.
  const focusTab = (useLocation().state as { tabFocus?: boolean } | null)?.tabFocus === true;
  const { data: me } = useMe();
  const can = useCan();
  const settings = useSettings();
  const readOnly = me?.read_only ?? false;

  const next = can('accounts.view') && (
    <LinkButton.Root variant='primary' size='medium' asChild>
      <Link to='/accounts'>
        {t('settings.nextStep')}
        {/* Forward in a right-to-left page. */}
        <LinkButton.Icon as={RiArrowLeftSLine} aria-hidden />
      </Link>
    </LinkButton.Root>
  );

  const frame = ({ body, save, onSubmit, message }: TabParts) => (
    <SettingsPage
      header={<PageHeader title={t('settings.title')} />}
      message={message}
      label={t('settings.tabs')}
      tabs={TABS.map((key) => ({ key, label: t(`settings.tab.${key}`) }))}
      tab={tab}
      onTabChange={(next) => void navigate(`/settings/${next}`, { state: { tabFocus: true } })}
      focusTab={focusTab}
      save={save}
      saveShortcut
      onSubmit={onSubmit ?? ((event) => event.preventDefault())}
      footer={next || undefined}
    >
      {body}
    </SettingsPage>
  );

  // The numbering reads its own list, not the settings.
  if (tab === 'numbering') return <NumberingTab>{frame}</NumberingTab>;
  if (settings.isPending) return frame({ body: <StateBlock state='loading' shape='form' /> });
  if (settings.isError) {
    return frame({ body: <StateBlock state='error' message={t('settings.loadError')} onRetry={() => void settings.refetch()} retrying={settings.isFetching} /> });
  }
  const Tab = tab === 'company' ? CompanyTab : DefaultsTab;
  return (
    <Tab data={settings.data} readOnly={readOnly}>
      {frame}
    </Tab>
  );
}
