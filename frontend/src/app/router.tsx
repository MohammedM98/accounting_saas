import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { createBrowserRouter, createMemoryRouter, useLocation, type RouteObject } from 'react-router';
import { isCurrent } from '@/components/shared/layout/sidebar';
import { ErrorBoundary } from './errors/ErrorBoundary';
import { ErrorPage } from './errors/ErrorPage';
import { AppShell, GoHome, RequireAbility } from './layout/AppShell';
import { companyNavigation, platformNavigation } from './layout/navigation';
import { ForgotPasswordPage } from '@/features/auth/forgot-password/Page';
import { ResetPasswordPage } from '@/features/auth/reset-password/Page';
import { LoginPage } from '@/features/auth/login/Page';
import { RegisterPage } from '@/features/auth/register/Page';
import { TwoFactorPage } from '@/features/auth/two-factor/Page';
import { AccountPage } from '@/features/account/Page';
import { AccountFormPage } from '@/features/accounts/form/Page';
import { AccountsTreePage } from '@/features/accounts/tree/Page';
import { AuditLogPage } from '@/features/audit-log/Page';
import { GeneralLedgerPage } from '@/features/reports/general-ledger/Page';
import { BranchesPage } from '@/features/branches/Page';
import { CashAccountsPage } from '@/features/cash-accounts/Page';
import { CostCentersPage } from '@/features/cost-centers/Page';
import { CurrenciesPage } from '@/features/currencies/Page';
import { FiscalYearsPage } from '@/features/fiscal-years/Page';
import { InvoiceFormPage } from '@/features/invoices/form/Page';
import { SalesInvoicesPage } from '@/features/invoices/list/Page';
import { JournalFormPage } from '@/features/journal/form/Page';
import { JournalListPage } from '@/features/journal/list/Page';
import { JournalViewPage } from '@/features/journal/view/Page';
import { PartnerFormPage } from '@/features/partners/form/Page';
import { PartnersListPage } from '@/features/partners/list/Page';
import { JournalPrintPage } from '@/features/journal/view/Print';
import { RolesPage } from '@/features/roles/Page';
import { SettingsScreen } from '@/features/settings/Page';
import { SubscriptionPage } from '@/features/subscription/Page';
import { TaxesPage } from '@/features/taxes/Page';
import { UserFormPage } from '@/features/users/form/Page';
import { UsersListPage } from '@/features/users/list/Page';

// A screen not built yet: its title, from the navigation item it stands for. Each screen's step
// replaces its route's element (ui-prompts 1.4) and keeps the guard.
// `screen`: the item of a route of its own that no path of the navigation holds (`/invoices/:id`).
function Pending({ screen }: { screen?: string }) {
  const { t } = useTranslation();
  const location = useLocation();
  const entries = [...companyNavigation, ...platformNavigation];
  // `/returns` without its `type` still names its screen: the first item on that path.
  const item =
    entries.filter((entry) => isCurrent(location, entry.to)).sort((a, b) => b.to.length - a.to.length)[0] ??
    entries.find((entry) => isCurrent({ pathname: location.pathname, search: '' }, entry.to.split('?')[0] ?? entry.to));
  return (
    <div className='flex flex-col gap-1'>
      <h1 className='text-title-h6 text-text-strong-950'>{t(`shell.nav.items.${screen ?? item?.key ?? 'dashboard'}`)}</h1>
      <p className='text-paragraph-sm text-text-sub-600'>{t('shell.page.pending')}</p>
    </div>
  );
}

// The dev pages: in development, and in a build with VITE_SHOW_DEV_PAGES=1 (the production-like
// stack, staging). A production build has neither, so the import below is dropped from its bundle.
const showDevPages = import.meta.env.DEV || import.meta.env.VITE_SHOW_DEV_PAGES === '1';
const devRoutes: RouteObject[] = showDevPages
  ? [
      {
        path: '/dev/ui',
        HydrateFallback: () => null,
        lazy: async () => ({ Component: (await import('./dev/UiGallery')).UiGallery }),
      },
      {
        path: '/dev/foundations/list',
        HydrateFallback: () => null,
        lazy: async () => ({ Component: (await import('./dev/foundations/List')).ListFoundation }),
      },
      {
        path: '/dev/foundations/report',
        HydrateFallback: () => null,
        lazy: async () => ({ Component: (await import('./dev/foundations/Report')).ReportFoundation }),
      },
      {
        path: '/dev/foundations/dashboard',
        HydrateFallback: () => null,
        lazy: async () => ({ Component: (await import('./dev/foundations/Dashboard')).DashboardFoundation }),
      },
      {
        path: '/dev/foundations/form',
        HydrateFallback: () => null,
        lazy: async () => ({ Component: (await import('./dev/foundations/Form')).FormFoundation }),
      },
      {
        path: '/dev/foundations/document-form',
        HydrateFallback: () => null,
        lazy: async () => ({ Component: (await import('./dev/foundations/DocumentForm')).DocumentFormFoundation }),
      },
      {
        path: '/dev/foundations/document-view',
        HydrateFallback: () => null,
        lazy: async () => ({ Component: (await import('./dev/foundations/DocumentView')).DocumentViewFoundation }),
      },
      {
        path: '/dev/foundations/tree',
        HydrateFallback: () => null,
        lazy: async () => ({ Component: (await import('./dev/foundations/Tree')).TreeFoundation }),
      },
      {
        path: '/dev/foundations/settings/:tab?',
        HydrateFallback: () => null,
        lazy: async () => ({ Component: (await import('./dev/foundations/Settings')).SettingsFoundation }),
      },
      {
        path: '/dev/foundations/auth',
        HydrateFallback: () => null,
        lazy: async () => ({ Component: (await import('./dev/foundations/Auth')).AuthFoundation }),
      },
      {
        path: '/dev/flows/:flow/:step?',
        HydrateFallback: () => null,
        lazy: async () => ({ Component: (await import('./dev/flows/Flows')).FlowPage }),
      },
      {
        path: '/dev/components',
        HydrateFallback: () => null,
        // The tables on this page ask the mocked API.
        lazy: async () => {
          const [page, mock] = await Promise.all([import('./dev/Components'), import('./dev/mock-api')]);
          await mock.startMockApi();
          return { Component: page.SharedComponents };
        },
      },
      {
        path: '/dev/style',
        HydrateFallback: () => null,
        lazy: async () => ({ Component: (await import('./dev/StyleGuide')).StyleGuide }),
      },
    ]
  : [];

// The screens built so far, by their navigation path; the others are Pending.
const BUILT: Record<string, ReactNode> = { '/accounts': <AccountsTreePage />, '/users': <UsersListPage />, '/roles': <RolesPage />, '/branches': <BranchesPage />, '/cost-centers': <CostCentersPage />, '/currencies': <CurrenciesPage />, '/fiscal-years': <FiscalYearsPage />, '/journal-entries': <JournalListPage />, '/sales-invoices': <SalesInvoicesPage />, '/partners': <PartnersListPage />, '/taxes': <TaxesPage />, '/cash-accounts': <CashAccountsPage />, '/settings': <SettingsScreen />, '/audit-log': <AuditLogPage />, '/reports/general-ledger': <GeneralLedgerPage />, '/subscription': <SubscriptionPage /> };
// A screen whose tabs are routes of their own (S1-12).
const TABBED: Record<string, string> = { '/settings': '/settings/:tab?' };

// One route per path of the navigation: `/returns` and `/partners` each hold two items of one ability.
const companyRoutes: RouteObject[] = [
  ...new Map(companyNavigation.map((entry) => [new URL(entry.to, 'http://shell').pathname, entry.ability])),
].map(([path, ability]) => ({
  path: TABBED[path] ?? path,
    element: <RequireAbility ability={ability}>{BUILT[path] ?? <Pending />}</RequireAbility>,
}));

/** The routes. Each screen adds or fills its route here (ui-prompts 1.4). */
export function createRoutes(): RouteObject[] {
  return [
    // The public pages of S1-01 to S1-05, outside the shell. A 401 lands on S1-01.
    { path: '/login', element: <LoginPage /> },
    { path: '/register', element: <RegisterPage /> },
    { path: '/forgot-password', element: <ForgotPasswordPage /> },
    { path: '/reset-password', element: <ResetPasswordPage /> },
    { path: '/two-factor', element: <TwoFactorPage /> },
    {
      element: <AppShell />,
      // The shell itself failed: the variant on a plain page (S1-14).
      errorElement: <ErrorBoundary plain />,
      children: [
        {
          // A page failed to load: the variant in its place, inside the shell.
          id: 'pages',
          errorElement: <ErrorBoundary />,
          children: [
            { index: true, element: <GoHome /> },
            ...companyRoutes,
            // The form routes open so far; each is the subscription page of S1-14 for a read-only company.
            ...(
              [
                // S2-06; S2-05's "قيد جديد", its draft rows and menu open it.
                ['/journal-entries/new', 'journal.create', <JournalFormPage />],
                ['/journal-entries/:id/edit', 'journal.create', <JournalFormPage />],
                // S3-06; S3-05's "جديد", its draft rows and menu open it.
                ['/sales-invoices/new', 'invoices.create', <InvoiceFormPage />],
                ['/sales-invoices/:id/edit', 'invoices.create', <InvoiceFormPage />],
                // S3-11 (PK-07-P4-09), opened from S3-05's row menu.
                ['/returns/new', 'invoices.create', null],
                // S3-02 (PK-06-P4-02); S3-01's "جديد", its rows and menu open it.
                ['/partners/new', 'partners.manage', <PartnerFormPage />],
                ['/partners/:id/edit', 'partners.manage', <PartnerFormPage />],
                // S1-09; S1-08's rows and "مستخدم جديد" open it.
                ['/users/new', 'users.manage', <UserFormPage />],
                ['/users/:id/edit', 'users.manage', <UserFormPage />],
                // S2-02; S2-01's actions and the audit log's account rows open it.
                ['/accounts/new', 'accounts.manage', <AccountFormPage />],
                ['/accounts/:id/edit', 'accounts.manage', <AccountFormPage />],
              ] as const
            ).map(([path, ability, page]) => ({
              path,
              // Keyed by path: React Router would reuse the guard, and its state, from the route before.
              element: (
                <RequireAbility key={path} ability={ability} write>
                  {page ?? <Pending />}
                </RequireAbility>
              ),
            })),
            ...platformNavigation.map((entry) => ({
              path: entry.to,
              element: (
                <RequireAbility platform>
                  <Pending />
                </RequireAbility>
              ),
            })),
            // S2-07, opened from S2-05's rows and after a post on S2-06; its print layout on a route of its own.
            {
              path: '/journal-entries/:id',
              element: (
                <RequireAbility ability='journal.view'>
                  <JournalViewPage />
                </RequireAbility>
              ),
            },
            {
              path: '/journal-entries/:id/print',
              element: (
                <RequireAbility ability='journal.view'>
                  <JournalPrintPage />
                </RequireAbility>
              ),
            },
            // S3-09 (PK-07-P4-05), opened from S3-05's rows.
            {
              path: '/invoices/:id',
              element: (
                <RequireAbility ability='invoices.view'>
                  <Pending screen='sales-invoices' />
                </RequireAbility>
              ),
            },
            // S2-03's rates of one currency: the end pane beside the list, or on a phone a page of its own.
            {
              path: '/currencies/:id/rates',
              element: (
                <RequireAbility ability='currencies.manage'>
                  <CurrenciesPage />
                </RequireAbility>
              ),
            },
            // S2-04's periods of one year: the end pane beside the list, or on a phone a page of its own.
            {
              path: '/fiscal-years/:id',
              element: (
                <RequireAbility ability='periods.manage'>
                  <FiscalYearsPage />
                </RequireAbility>
              ),
            },
            // S1-07, open to every signed-in user; its two-factor tab is where require_two_factor sends.
            { path: '/account/:tab?/*', element: <AccountPage /> },
            // An unknown route: the 404 variant (S1-14).
            { path: '*', element: <ErrorPage variant='not_found' /> },
          ],
        },
      ],
    },
    ...devRoutes,
  ];
}

export const routes = createRoutes();

export function createAppRouter(history: 'browser' | 'memory' = 'browser') {
  return history === 'memory' ? createMemoryRouter(routes) : createBrowserRouter(routes);
}

export type AppRouter = ReturnType<typeof createAppRouter>;
