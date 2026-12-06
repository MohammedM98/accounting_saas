import { useMutation, useQueryClient } from '@tanstack/react-query';
import { api } from '@/lib/api';
import { meQueryKey, type Me } from '@/lib/permissions';
import type { PasswordValues, ProfileValues } from './schema';

// The calls of S1-07 part 5, by tab.

/** `PUT /api/v1/me`: the answer is the user object of `GET /api/v1/me`, put in its place so the top bar shows the new name. */
export function useSaveProfile() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (body: ProfileValues) => api.put<{ data: Me['user'] }>('/api/v1/me', body),
    onSuccess: ({ data: user }) => {
      queryClient.setQueryData<{ data: Me }>(meQueryKey, (answer) => answer && { data: { ...answer.data, user } });
    },
  });
}

/** `PUT /api/v1/me/password`: the server ends every other session of the user (SB-07). */
export function useChangePassword() {
  return useMutation({
    mutationFn: (body: PasswordValues) => api.put<{ data: { changed: true } }>('/api/v1/me/password', body),
  });
}

// The calls of the two-factor tab (PK-02-P3-04). Turning off reads `GET /api/v1/me` again, so the tab
// and `two_factor_enabled_at` follow (decision 58); after the confirm the tab reads it (in a company that
// requires two-factor, once the codes were seen). The start and new codes change nothing `/me` shows.

export type TwoFactorSetup = { qr_svg: string; setup_key: string };

/** `POST /api/v1/me/two-factor`: a new unconfirmed secret, after the current password (decision 55). */
export function useStartTwoFactor() {
  return useMutation({
    mutationFn: (current_password: string) => api.post<{ data: TwoFactorSetup }>('/api/v1/me/two-factor', { current_password }),
  });
}

/** `POST /api/v1/me/two-factor/confirm`: two-factor is on; the eight recovery codes come once. */
export function useConfirmTwoFactor() {
  return useMutation({
    mutationFn: (code: string) => api.post<{ data: { recovery_codes: string[] } }>('/api/v1/me/two-factor/confirm', { code }),
  });
}

/** `POST /api/v1/me/two-factor/recovery-codes`: eight new codes; the old ones stop working. */
export function useNewRecoveryCodes() {
  return useMutation({
    mutationFn: (current_password: string) => api.post<{ data: { recovery_codes: string[] } }>('/api/v1/me/two-factor/recovery-codes', { current_password }),
  });
}

/** `DELETE /api/v1/me/two-factor`, after the current password. */
export function useTurnOffTwoFactor() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (current_password: string) => api.delete<{ data: { two_factor_enabled: false } }>('/api/v1/me/two-factor', { current_password }),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: meQueryKey }),
  });
}

// The calls of the sessions tab (PK-02-P3-05): `GET /api/v1/me/sessions` is read by the tab's DataTable.

export const sessionsQueryKey = ['me', 'sessions'] as const;

export type Session = { id: string; device: string; ip_address: string; last_activity: string; is_current: boolean };

/** `DELETE /api/v1/me/sessions/{id}` with the session's hash, or `DELETE /api/v1/me/sessions` for every other. Either way the list is read again. */
export function useEndSessions() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (id: string | null) => api.delete<{ data: { ended: true } }>(id === null ? '/api/v1/me/sessions' : `/api/v1/me/sessions/${encodeURIComponent(id)}`),
    onSettled: () => queryClient.invalidateQueries({ queryKey: sessionsQueryKey }),
  });
}
