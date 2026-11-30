import {
  RiBankCardLine,
  RiBillLine,
  RiBook2Line,
  RiBookOpenLine,
  RiBuildingLine,
  RiCalendarLine,
  RiDashboardLine,
  RiDownloadLine,
  RiExchangeLine,
  RiFileChartLine,
  RiFileList2Line,
  RiFileList3Line,
  RiFileReduceLine,
  RiFileUserLine,
  RiFundsLine,
  RiGovernmentLine,
  RiGroupLine,
  RiHistoryLine,
  RiNodeTree,
  RiPercentLine,
  RiPriceTag3Line,
  RiReceiptLine,
  RiSafe2Line,
  RiScales3Line,
  RiSettings3Line,
  RiShieldUserLine,
  RiShoppingCart2Line,
  RiStackLine,
  RiStore2Line,
  RiTableLine,
  RiTeamLine,
  RiTimeLine,
  RiTruckLine,
  RiUploadLine,
  type RemixiconComponentType,
} from '@remixicon/react';
import type { TFunction } from 'i18next';
import type { SidebarSection } from '@/components/shared/layout/sidebar';
import { holds, type Ability, type Me } from '@/lib/permissions';

// The navigation of the app shell as data (S1-06 part 1): one row of the screens' table each, in
// its order. A row's label is `shell.nav.items.<key>` and its section's `shell.nav.sections.<section>`.

export type NavSection = 'home' | 'sales' | 'purchases' | 'cash' | 'accounting' | 'reports' | 'settings';

export type NavEntry = {
  key: string;
  section: NavSection;
  to: string;
  /** The ability that opens the screen; a write of a read-only company does not close it. */
  ability: Ability;
  icon: RemixiconComponentType;
};

export const companyNavigation: NavEntry[] = [
  { key: 'dashboard', section: 'home', to: '/dashboard', ability: 'reports.view', icon: RiDashboardLine },
  { key: 'sales-invoices', section: 'sales', to: '/sales-invoices', ability: 'invoices.view', icon: RiFileList3Line },
  { key: 'sales-returns', section: 'sales', to: '/returns?type=sales_return', ability: 'invoices.view', icon: RiFileReduceLine },
  { key: 'customers', section: 'sales', to: '/partners?kind=customer', ability: 'partners.view', icon: RiTeamLine },
  { key: 'purchase-invoices', section: 'purchases', to: '/purchase-invoices', ability: 'invoices.view', icon: RiShoppingCart2Line },
  { key: 'purchase-returns', section: 'purchases', to: '/returns?type=purchase_return', ability: 'invoices.view', icon: RiFileReduceLine },
  { key: 'suppliers', section: 'purchases', to: '/partners?kind=supplier', ability: 'partners.view', icon: RiTruckLine },
  { key: 'vouchers', section: 'cash', to: '/vouchers', ability: 'vouchers.view', icon: RiReceiptLine },
  { key: 'cheques', section: 'cash', to: '/cheques', ability: 'cheques.view', icon: RiBankCardLine },
  { key: 'partner-statement', section: 'cash', to: '/partner-statement', ability: 'partners.view', icon: RiFileUserLine },
  { key: 'debt-aging', section: 'cash', to: '/debt-aging', ability: 'partners.view', icon: RiTimeLine },
  { key: 'cash-accounts', section: 'cash', to: '/cash-accounts', ability: 'cash-accounts.manage', icon: RiSafe2Line },
  { key: 'journal-entries', section: 'accounting', to: '/journal-entries', ability: 'journal.view', icon: RiBookOpenLine },
  { key: 'general-ledger', section: 'accounting', to: '/reports/general-ledger', ability: 'reports.view', icon: RiBook2Line },
  { key: 'accounts', section: 'accounting', to: '/accounts', ability: 'accounts.view', icon: RiNodeTree },
  { key: 'cost-centers', section: 'accounting', to: '/cost-centers', ability: 'cost-centers.manage', icon: RiStackLine },
  { key: 'currencies', section: 'accounting', to: '/currencies', ability: 'currencies.manage', icon: RiExchangeLine },
  { key: 'fiscal-years', section: 'accounting', to: '/fiscal-years', ability: 'periods.manage', icon: RiCalendarLine },
  { key: 'taxes', section: 'accounting', to: '/taxes', ability: 'taxes.manage', icon: RiPercentLine },
  { key: 'reports', section: 'reports', to: '/reports', ability: 'reports.view', icon: RiFileChartLine },
  { key: 'trial-balance', section: 'reports', to: '/reports/trial-balance', ability: 'reports.view', icon: RiScales3Line },
  { key: 'income-statement', section: 'reports', to: '/reports/income-statement', ability: 'reports.view', icon: RiFundsLine },
  { key: 'balance-sheet', section: 'reports', to: '/reports/balance-sheet', ability: 'reports.view', icon: RiTableLine },
  { key: 'account-statement', section: 'reports', to: '/reports/account-statement', ability: 'reports.view', icon: RiFileList2Line },
  { key: 'tax-report', section: 'reports', to: '/reports/tax', ability: 'reports.view', icon: RiGovernmentLine },
  { key: 'settings', section: 'settings', to: '/settings', ability: 'settings.manage', icon: RiSettings3Line },
  { key: 'users', section: 'settings', to: '/users', ability: 'users.manage', icon: RiGroupLine },
  { key: 'roles', section: 'settings', to: '/roles', ability: 'roles.view', icon: RiShieldUserLine },
  { key: 'branches', section: 'settings', to: '/branches', ability: 'branches.manage', icon: RiStore2Line },
  { key: 'audit-log', section: 'settings', to: '/audit-log', ability: 'audit.view', icon: RiHistoryLine },
  { key: 'subscription', section: 'settings', to: '/subscription', ability: 'subscription.manage', icon: RiBillLine },
  { key: 'import', section: 'settings', to: '/import', ability: 'data.import', icon: RiUploadLine },
  { key: 'export', section: 'settings', to: '/export', ability: 'data.export', icon: RiDownloadLine },
];

/** The platform owner's navigation, in one section with no label; never a company's (SB-01). */
export const platformNavigation: Omit<NavEntry, 'ability' | 'section'>[] = [
  { key: 'platform', to: '/platform', icon: RiDashboardLine },
  { key: 'platform-companies', to: '/platform/companies', icon: RiBuildingLine },
  { key: 'platform-plans', to: '/platform/plans', icon: RiPriceTag3Line },
];

const sectionOrder: NavSection[] = ['home', 'sales', 'purchases', 'cash', 'accounting', 'reports', 'settings'];

/** The sidebar's sections for this user, translated; a section left with no item is dropped by the sidebar. */
export function navigationFor(me: Me, t: TFunction): SidebarSection[] {
  const item = (entry: Omit<NavEntry, 'ability' | 'section'>) => ({
    key: entry.key,
    label: t(`shell.nav.items.${entry.key}`),
    to: entry.to,
    icon: entry.icon,
  });
  if (me.user.is_platform_owner) return [{ key: 'platform', items: platformNavigation.map(item) }];
  return sectionOrder.map((section) => ({
    key: section,
    label: section === 'home' ? undefined : t(`shell.nav.sections.${section}`),
    items: companyNavigation.filter((entry) => entry.section === section && holds(me, entry.ability)).map(item),
  }));
}
