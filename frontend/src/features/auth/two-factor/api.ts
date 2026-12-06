import { useMutation, useQueryClient } from '@tanstack/react-query';
import { api } from '@/lib/api';
import { meQueryKey, type Me } from '@/lib/permissions';
import type { ChallengeField } from './schema';

// The call of S1-05 part 5: `POST /api/v1/two-factor-challenge` with the pending sign-in of the session
// (lib/api fetches the CSRF cookie before the first write), then `GET /api/v1/me` for the shell.

export type ChallengeBody = Partial<Record<ChallengeField, string>>;

export function useChallenge() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: async (body: ChallengeBody) => {
      await api.post<{ data: { signed_in: true } }>('/api/v1/two-factor-challenge', body);
      // Signed in either way: if `/me` fails, the shell shows that failure with its retry.
      await queryClient.fetchQuery({ queryKey: meQueryKey, queryFn: () => api.get<{ data: Me }>('/api/v1/me') }).catch(() => undefined);
    },
  });
}
