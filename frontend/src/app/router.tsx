import { useTranslation } from 'react-i18next';
import { createBrowserRouter, createMemoryRouter, useLocation, type RouteObject } from 'react-router';
import { isCurrent } from '@/components/shared/layout/sidebar';
import { AppShell, GoHome, RequireAbility, type SwitchLists } from './layout/AppShell';
import { companyNavigation, platformNavigation } from './layout/navigation';

// A screen not built yet: its title, from the navigation item it stands for. Each screen's step
// replaces its route's element (ui-prompts 1.4) and keeps the guard.
function Pending({ titleKey }: { titleKey?: string }) {
  const { t } = useTranslation();
  const location = useLocation();
  const entries = [...companyNavigation, ...platformNavigation];
  // `/returns` without its `type` still names its screen: the first item on that path.
  const item =
    entries.filter((entry) => isCurrent(location, entry.to)).sort((a, b) => b.to.length - a.to.length)[0] ??
    entries.find((entry) => isCurrent({ pathname: location.pathname, search: '' }, entry.to.split('?')[0] ?? entry.to));
  return (
    <div className='flex flex-col gap-1'>
      <h1 className='text-title-h6 text-text-strong-950'>{t(titleKey ?? `shell.nav.items.${item?.key ?? 'dashboard'}`)}</h1>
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
        path: '/dev/style',
        HydrateFallback: () => null,
        lazy: async () => ({ Component: (await import('./dev/StyleGuide')).StyleGuide }),
      },
    ]
  : [];

// One route per path of the navigation: `/returns` and `/partners` each hold two items of one ability.
const companyRoutes: RouteObject[] = [
  ...new Map(companyNavigation.map((entry) => [new URL(entry.to, 'http://shell').pathname, entry.ability])),
].map(([path, ability]) => ({
  path,
  element: (
    <RequireAbility ability={ability}>
      <Pending />
    </RequireAbility>
  ),
}));

/**
 * The routes. Each screen adds or fills its route here (ui-prompts 1.4). `lists` gives the switches
 * their lists until PK-03 and PK-04 serve them.
 */
export function createRoutes(lists?: SwitchLists): RouteObject[] {
  return [
    // S1-01, outside the shell: a 401 lands here (PK-01 builds the page).
    { path: '/login', element: <Pending titleKey='shell.page.signIn' /> },
    {
      element: <AppShell lists={lists} />,
      children: [
        { index: true, element: <GoHome /> },
        ...companyRoutes,
        {
          path: '/journal-entries/new',
          element: (
            <RequireAbility ability='journal.create' write>
              <Pending />
            </RequireAbility>
          ),
        },
        ...platformNavigation.map((entry) => ({
          path: entry.to,
          element: (
            <RequireAbility platform>
              <Pending />
            </RequireAbility>
          ),
        })),
        // S1-07, open to every signed-in user; its two-factor tab is where require_two_factor sends.
        { path: '/account/*', element: <Pending titleKey='shell.page.account' /> },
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
