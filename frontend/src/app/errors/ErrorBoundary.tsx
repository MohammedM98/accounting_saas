import { useLocation, useRouteError } from 'react-router';
import { navigation as fullPage } from '@/lib/api';
import { ErrorPage } from './ErrorPage';

/**
 * The router's error boundary (S1-14): when a page fails to load (its code, or an error while it
 * renders), the variant shows in its place. Inside the shell it keeps the sidebar; `plain` is the
 * boundary around the shell itself. "إعادة المحاولة" loads the page again from the server, which
 * also picks up a new build whose files replaced the ones that failed.
 */
export function ErrorBoundary({ plain = false }: { plain?: boolean }) {
  const error = useRouteError();
  const { pathname, search, hash } = useLocation();
  return <ErrorPage error={error} plain={plain} onRetry={() => fullPage.go(pathname + search + hash)} />;
}
