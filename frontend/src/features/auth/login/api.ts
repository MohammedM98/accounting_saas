import { useMutation, useQueryClient } from '@tanstack/react-query';
import { api } from '@/lib/api';
import { meQueryKey, type Me } from '@/lib/permissions';
import type { LoginValues } from './schema';

// The call of S1-01 part 5: the CSRF cookie and `POST /api/v1/login` (lib/api fetches the cookie before
// the first write), then `GET /api/v1/me` for the shell.

export const TWO_FACTOR = '/two-factor';

/** Signs in and answers where to go: S1-05 for two-factor, else `to`, with `/me` already loaded. */
export function useSignIn(to: string) {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: async (values: LoginValues) => {
      const { data } = await api.post<{ data: { two_factor: boolean } }>('/api/v1/login', values);
      // S1-05 keeps the page to return to for after the code.
      if (data.two_factor) return to === '/' ? TWO_FACTOR : `${TWO_FACTOR}?return=${encodeURIComponent(to)}`;
      // Signed in either way: if `/me` fails, the shell shows that failure with its retry.
      await queryClient.fetchQuery({ queryKey: meQueryKey, queryFn: () => api.get<{ data: Me }>('/api/v1/me') }).catch(() => undefined);
      return to;
    },
  });
}
