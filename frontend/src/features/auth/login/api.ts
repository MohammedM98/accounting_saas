import { useMutation, useQueryClient } from '@tanstack/react-query';
import { api } from '@/lib/api';
import { meQueryKey, type Me } from '@/lib/permissions';
import type { LoginValues } from './schema';

// The call of S1-01 part 5: the CSRF cookie and `POST /api/v1/login` (lib/api fetches the cookie before
// the first write), then `GET /api/v1/me` for the shell.

const TWO_FACTOR = '/two-factor';
// The public pages of S1-01 to S1-05: never a page to return to, or S1-01 and S1-05 would send a
// signed-in user to each other without end.
const PUBLIC = ['/login', '/register', '/forgot-password', '/reset-password', TWO_FACTOR];

/** The page a 401 sent the user from (lib/api), only when it is a page of this app other than S1-01 to S1-05. */
export function returnTarget(search: string): URL | null {
  const value = new URLSearchParams(search).get('return');
  if (!value?.startsWith('/')) return null;
  const url = new URL(value, window.location.origin);
  return url.origin === window.location.origin && !PUBLIC.includes(url.pathname) ? url : null;
}

/** Where to go next, and the history state that goes with it: S1-05 knows a pending sign-in by it. */
export type Next = { path: string; state: { pending: true } | null };

/** Signs in and answers where to go: S1-05 for two-factor, else `to`, with `/me` already loaded. */
export function useSignIn(to: string) {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: async (values: LoginValues): Promise<Next> => {
      const { data } = await api.post<{ data: { two_factor: boolean } }>('/api/v1/login', values);
      // S1-05 keeps the page to return to for after the code.
      if (data.two_factor) {
        return { path: to === '/' ? TWO_FACTOR : `${TWO_FACTOR}?return=${encodeURIComponent(to)}`, state: { pending: true } };
      }
      // Signed in either way: if `/me` fails, the shell shows that failure with its retry.
      await queryClient.fetchQuery({ queryKey: meQueryKey, queryFn: () => api.get<{ data: Me }>('/api/v1/me') }).catch(() => undefined);
      return { path: to, state: null };
    },
  });
}
