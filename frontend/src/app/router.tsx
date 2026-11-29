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

// Each screen adds its route here (ui-prompts 1.4).
export const routes: RouteObject[] = [{ path: '/', element: <Home /> }];

export function createAppRouter(history: 'browser' | 'memory' = 'browser') {
  return history === 'memory' ? createMemoryRouter(routes) : createBrowserRouter(routes);
}

export type AppRouter = ReturnType<typeof createAppRouter>;
