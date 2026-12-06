import type { FormEvent, ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Navigate, useNavigate, useParams } from 'react-router';
import { PageHeader } from '@/components/shared/page-header';
import { SettingsPage } from '@/components/shared/layout/settings-page';
import { useMe, type Me } from '@/lib/permissions';
import { usePasswordTab } from './PasswordTab';
import { useProfileTab } from './ProfileTab';

// S1-07 My account (docs/screens/S1.md) on SettingsPage: "حسابي", the four tabs, each its own route
// (`/account/profile` …), and the open tab. Every signed-in user, the platform owner too, on their own
// account. The two-factor and the sessions tabs are built by PK-02-P4-05. A company that requires
// two-factor of a user without it shows only the two-factor tab (S1-06 part 4); the shell sends there.

const TABS = ['profile', 'password', 'two-factor', 'sessions'] as const;
type Tab = (typeof TABS)[number];

/** What a tab gives the page: its sections, "حفظ" (or its own main button), the submit and the message at the top. */
export type TabParts = { body: ReactNode; save?: ReactNode; onSubmit: (event: FormEvent<HTMLFormElement>) => void; message?: ReactNode };

export function AccountPage() {
  const { tab } = useParams();
  // The shell draws the page only once `GET /api/v1/me` has answered.
  const { data: me } = useMe();
  if (!me) return null;
  const tabs: readonly Tab[] = me.require_two_factor && !me.user.two_factor_enabled ? ['two-factor'] : TABS;
  const open = tabs.find((key) => key === tab);
  if (!open) return <Navigate to={`/account/${tabs[0]}`} replace />;
  return <Account me={me} tabs={tabs} tab={open} />;
}

// One page for every tab: the header and the tab list stay mounted, so the focus stays on the tab
// that was chosen. Each tab keeps what was typed in it while another is open.
function Account({ me, tabs, tab }: { me: Me; tabs: readonly Tab[]; tab: Tab }) {
  const { t } = useTranslation();
  const navigate = useNavigate();
  const profile = useProfileTab(me);
  const password = usePasswordTab(me.user.email);
  const pending: TabParts = { body: <p>{t('shell.page.pending')}</p>, onSubmit: (event) => event.preventDefault() };
  const parts = tab === 'profile' ? profile : tab === 'password' ? password : pending;

  return (
    <SettingsPage
      header={<PageHeader title={t('account.title')} />}
      message={parts.message}
      label={t('account.tabs')}
      tabs={tabs.map((key) => ({ key, label: t(`account.tab.${key}`) }))}
      tab={tab}
      onTabChange={(next) => void navigate(`/account/${next}`)}
      save={parts.save}
      onSubmit={parts.onSubmit}
    >
      {parts.body}
    </SettingsPage>
  );
}
