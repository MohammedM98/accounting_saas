import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api } from '@/lib/api';

// The calls of S1-08 part 5. The list itself is DataTable's (`GET /api/v1/users`, paged, sorted and
// filtered on the server); after switching a user off or on the list is read again, so the badge
// shows what the server holds.

/** A row of `GET /api/v1/users`. */
export type User = {
  id: number;
  name: string;
  email: string;
  phone: string | null;
  is_active: boolean;
  is_owner: boolean;
  two_factor_enabled: boolean;
  last_login_at: string | null;
  role: { id: number; key: string; name_ar: string } | null;
  branch: { id: number; name: string } | null;
};

export type Role = { id: number; key: string; name_ar: string; is_system: boolean; abilities: string[]; users_count: number };

export const usersQueryKey = ['users'] as const;

/** `GET /api/v1/roles`: the four roles, for the role filter. */
export function useRoles() {
  return useQuery({
    queryKey: ['roles'],
    queryFn: () => api.get<{ data: Role[] }>('/api/v1/roles'),
    select: (answer) => answer.data,
  });
}

/** `POST /api/v1/users/{id}/deactivate` (ends the user's sessions, SB-07) or `/activate`. */
export function useSetActive() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ user, active }: { user: User; active: boolean }) => api.post<{ data: User }>(`/api/v1/users/${user.id}/${active ? 'activate' : 'deactivate'}`),
    onSettled: () => queryClient.invalidateQueries({ queryKey: usersQueryKey }),
  });
}
