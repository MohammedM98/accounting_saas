import { useTranslation } from 'react-i18next';
import { createBrowserRouter, createMemoryRouter, type RouteObject } from 'react-router';

// The bare app root until the app shell (PK-00-P4-07) sends `/` to the user's home page.
function Home() {
  const { t } = useTranslation();
  return (
    <main>
      <h1>{t('app.name')}</h1>
    </main>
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

// Each screen adds its route here (ui-prompts 1.4).
export const routes: RouteObject[] = [{ path: '/', element: <Home /> }, ...devRoutes];

export function createAppRouter(history: 'browser' | 'memory' = 'browser') {
  return history === 'memory' ? createMemoryRouter(routes) : createBrowserRouter(routes);
}

export type AppRouter = ReturnType<typeof createAppRouter>;
