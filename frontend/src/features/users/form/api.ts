import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { rolesQueryKey } from '@/features/roles/api';
import { api } from '@/lib/api';
import type { Me } from '@/lib/permissions';
import { usersQueryKey, type User } from '../list/api';
import type { UserValues } from './schema';

// The calls of S1-09 part 5. `GET /api/v1/users/{id}` is the list's row plus `email_verified_at`. A
// save, a switch and a two-factor reset each mark the list stale, so S1-08 reads what the server holds.

export type UserRecord = User & { email_verified_at: string | null };

export const userQueryKey = (id: string) => [...usersQueryKey, 'one', id] as const;

/** `GET /api/v1/users/{id}`; a user of another company answers 404. */
export function useUser(id: string | undefined) {
  return useQuery({
    queryKey: userQueryKey(id ?? ''),
    queryFn: () => api.get<{ data: UserRecord }>(`/api/v1/users/${id}`),
    select: (answer) => answer.data,
    enabled: id !== undefined,
  });
}

/** `POST /api/v1/users`, or `PUT /api/v1/users/{id}` (the password only when it is to change). */
export function useSaveUser(id: string | undefined) {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (values: UserValues) => (id === undefined ? api.post<{ data: UserRecord }>('/api/v1/users', values) : api.put<{ data: UserRecord }>(`/api/v1/users/${id}`, values)),
    onSuccess: () => Promise.all([queryClient.invalidateQueries({ queryKey: usersQueryKey }), queryClient.invalidateQueries({ queryKey: rolesQueryKey })]),
  });
}

/** The switches of S1-08 and the two-factor reset: each answers the user, shown in place. */
export function useUserAction(id: string) {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (action: 'deactivate' | 'activate' | 'reset-two-factor') =>
      action === 'reset-two-factor' ? api.delete<{ data: UserRecord }>(`/api/v1/users/${id}/two-factor`) : api.post<{ data: UserRecord }>(`/api/v1/users/${id}/${action}`),
    onSuccess: (answer) => {
      queryClient.setQueryData(userQueryKey(id), answer);
      void queryClient.invalidateQueries({ queryKey: rolesQueryKey });
      void queryClient.invalidateQueries({
        queryKey: usersQueryKey,
        predicate: (query) => query.queryKey[1] !== 'one',
      });
    },
  });
}

export type BranchOption = { id: number; name: string };

/**
 * The branches of "الفرع الافتراضي" until PK-03-P4-01 serves `GET /api/v1/branches` (decision 59):
 * the signed-in owner's own branch, the company's default since registration, and the edited user's.
 */
export function branchOptions(me: Me, user: UserRecord | undefined): BranchOption[] {
  const known = [me.user.branch, user?.branch].filter((branch): branch is BranchOption => Boolean(branch));
  return [...new Map(known.map((branch) => [branch.id, branch])).values()];
}
