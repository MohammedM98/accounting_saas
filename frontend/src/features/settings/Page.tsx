import { useTranslation } from 'react-i18next';
import { Navigate, useNavigate, useParams } from 'react-router';
import { PageHeader } from '@/components/shared/page-header';
import { SettingsPage } from '@/components/shared/layout/settings-page';
import { StateBlock } from '@/components/shared/state-block';
import { useMe } from '@/lib/permissions';
import { useSettings } from './api';
import { CompanyTab, type TabParts } from './CompanyTab';

// S1-12 Company settings (docs/screens/S1.md) on SettingsPage: "إعدادات الشركة" and its three tabs, each
// its own route (`/settings/company`, `/settings/numbering`, `/settings/defaults`). `settings.manage`
// only; the route's guard shows the 403 page to anyone else. The numbering and defaults tabs and the
// link to the next step of F2 come with PK-03-P4-03.

const TABS = ['company', 'numbering', 'defaults'] as const;
type Tab = (typeof TABS)[number];

export function SettingsScreen() {
  const { tab } = useParams();
  const open = TABS.find((key) => key === tab);
  if (!open) return <Navigate to='/settings/company' replace />;
  return <Settings tab={open} />;
}

// One page for every tab: the header and the tab list stay mounted, so the focus stays on the tab
// that was chosen.
function Settings({ tab }: { tab: Tab }) {
  const { t } = useTranslation();
  const navigate = useNavigate();
  const { data: me } = useMe();
  const settings = useSettings();

  const frame = ({ body, save, onSubmit, message }: TabParts) => (
    <SettingsPage
      header={<PageHeader title={t('settings.title')} />}
      message={message}
      label={t('settings.tabs')}
      tabs={TABS.map((key) => ({ key, label: t(`settings.tab.${key}`) }))}
      tab={tab}
      onTabChange={(next) => void navigate(`/settings/${next}`)}
      save={save}
      saveShortcut
      onSubmit={onSubmit ?? ((event) => event.preventDefault())}
    >
      {body}
    </SettingsPage>
  );

  if (settings.isPending) return frame({ body: <StateBlock state='loading' shape='form' /> });
  if (settings.isError) {
    return frame({ body: <StateBlock state='error' message={t('settings.loadError')} onRetry={() => void settings.refetch()} retrying={settings.isFetching} /> });
  }
  if (tab !== 'company') return frame({ body: <StateBlock state='empty' text={t('shell.page.pending')} /> });
  return (
    <CompanyTab data={settings.data} readOnly={me?.read_only ?? false}>
      {frame}
    </CompanyTab>
  );
}
