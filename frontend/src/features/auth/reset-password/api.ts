import { useMutation, useQueryClient } from '@tanstack/react-query';
import { api } from '@/lib/api';
import { meQueryKey } from '@/lib/permissions';
import type { ResetPasswordValues } from './schema';

// The call of S1-04 part 5: the CSRF cookie and `POST /api/v1/reset-password` (lib/api fetches the
// cookie before the first write), with the token and email of the link.

export type ResetPasswordBody = ResetPasswordValues & { token: string; email: string };

export function useResetPassword() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (body: ResetPasswordBody) => api.post<{ data: { reset: true } }>('/api/v1/reset-password', body),
    // The reset ended every session of the user (SB-07): a `me` kept from before must not open the app.
    onSuccess: () => queryClient.removeQueries({ queryKey: meQueryKey }),
  });
}
